<?php
/**
 * Track Event API Endpoint
 *
 * Receives conversion events from frontend and stores in SQLite
 *
 * POST /api/track-event.php
 * Body: { "event": "phone_reveal", "page": "/contact/", "meta": {} }
 *
 * This endpoint is unauthenticated by design -- it is called from the page by
 * an anonymous visitor. Everything an anonymous caller can make it write is
 * therefore bounded here, in this order:
 *
 *   1. the configured `track` rate limit, BEFORE the body is read, so a flood
 *      costs us a limiter lookup rather than a parse and an INSERT;
 *   2. a hard ceiling on the request body;
 *   3. a ceiling on the stored metadata, and on every other stored field;
 *   4. a retention cap on the events table itself.
 *
 * Until 2026-09 it had none of the four: the `track` policy existed in
 * config/rate-limit.php and was never called, so 65 requests a second were
 * accepted against a limit of 60 a minute, and a single request could store a
 * quarter of a megabyte. Reported privately by Ahmet Eren Yay
 * (https://github.com/ByYay). tests/security/track-event-growth.sh is his
 * bounded reproduction, kept as a regression test.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Support\Analytics;
use App\Support\ClientIp;
use App\Support\RateLimit;

/** Hard ceiling on the whole request body. */
const TRACK_EVENT_MAX_BODY = 16384;

/** Hard ceiling on the JSON-encoded metadata that gets stored. */
const TRACK_EVENT_MAX_META = 4096;

/**
 * Ceilings for the remaining stored columns. A value over its limit is
 * truncated rather than refused: these come from the browser and the proxy,
 * not from the caller's intent, and dropping a real conversion event because
 * a referer was long would trade a storage bug for a reporting one.
 */
const TRACK_EVENT_FIELD_LIMITS = [
    'page_url'   => 2048,
    'session_id' => 64,
    'ip'         => 45,
    'user_agent' => 512,
    'referer'    => 2048,
];

header('Content-Type: application/json');

// CORS: only echo back the configured site origin. No wildcard.
$allowedOrigin = rtrim(config('site_url', ''), '/');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin === $allowedOrigin || $origin === str_replace('https://', 'http://', $allowedOrigin)) {
    header("Access-Control-Allow-Origin: $origin");
} else {
    header("Access-Control-Allow-Origin: $allowedOrigin");
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Rate limit first. Before the body is read, before it is parsed, and before
// anything is written: the whole point is that a flood must not be able to
// buy work from us. The client key comes from ClientIp, which honours
// forwarding headers only from a trusted proxy -- keying on a raw
// X-Forwarded-For would let one caller be a new client on every request and
// the limit would be decoration.
$rl = new RateLimit();
$verdict = $rl->hit('track', ClientIp::limiterKey());
if (!$verdict['allowed']) {
    $rl->deny($verdict['retry_after']);
}

// Refuse an oversized body without reading it, when the caller declares one.
$declared = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($declared > TRACK_EVENT_MAX_BODY) {
    http_response_code(413);
    echo json_encode(['error' => 'Payload too large']);
    exit;
}

// And check again after reading it, because Content-Length is the caller's
// claim about the caller's own request.
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > TRACK_EVENT_MAX_BODY) {
    http_response_code(413);
    echo json_encode(['error' => 'Payload too large']);
    exit;
}

$input = json_decode($raw, true);

if (!$input || empty($input['event'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing event type']);
    exit;
}

// Validate event type
$allowedEvents = [
    'phone_reveal',
    'phone_click',
    'form_submit',
    'form_start',
    'cta_click',
    'quote_request',
    'email_click',
    'whatsapp_click',
    'newsletter_subscribe',
];

$eventType = $input['event'];
if (!in_array($eventType, $allowedEvents)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid event type']);
    exit;
}

// Get storage path
$storagePath = defined('SITE_STORAGE_PATH')
    ? SITE_STORAGE_PATH
    : dirname(__DIR__, 2) . '/storage';

$dbPath = $storagePath . '/analytics/visits.db';

// Ensure directory exists
$dir = dirname($dbPath);
if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Create events table if not exists
    $db->exec("
        CREATE TABLE IF NOT EXISTS events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type TEXT NOT NULL,
            page_url TEXT,
            session_id TEXT,
            ip TEXT,
            user_agent TEXT,
            referer TEXT,
            metadata TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // Create indexes
    $db->exec("CREATE INDEX IF NOT EXISTS idx_events_type ON events(event_type)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_events_created ON events(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_events_session ON events(session_id)");

    // Cap the table itself. Without this the row count is bounded only by the
    // disk, which is what made a rate limit alone insufficient.
    Analytics::ensureEventsTrigger($db);

    // Get client info. The IP is resolved the same way the admin lockout
    // resolves it, so a forwarding header is believed only from a trusted
    // proxy and the stored value is not simply whatever the caller sent.
    // Only a shortened address is stored.
    $ip = ClientIp::shorten(ClientIp::resolve()) ?? '';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';

    // Session ID from cookie or generate
    $sessionId = $_COOKIE['_cg_sid'] ?? bin2hex(random_bytes(16));

    // The metadata is the only field whose size the caller fully controls, so
    // it is refused rather than truncated: silently storing half of somebody's
    // JSON would leave a row that looks like data and parses as garbage.
    $metadata = json_encode($input['meta'] ?? []);
    if ($metadata === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid meta']);
        exit;
    }
    if (strlen($metadata) > TRACK_EVENT_MAX_META) {
        http_response_code(413);
        echo json_encode(['error' => 'Meta too large']);
        exit;
    }

    // A non-scalar where a string belongs is the caller's problem, not a
    // reason to store the word "Array": JSON lets `page` be an object.
    $bounded = static function (mixed $value, string $field): string {
        $string = is_scalar($value) ? (string) $value : '';
        $limit = TRACK_EVENT_FIELD_LIMITS[$field];
        return strlen($string) > $limit ? substr($string, 0, $limit) : $string;
    };

    // Insert event
    $stmt = $db->prepare("
        INSERT INTO events (event_type, page_url, session_id, ip, user_agent, referer, metadata, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, datetime('now'))
    ");

    $stmt->execute([
        $eventType,
        $bounded($input['page'] ?? '', 'page_url'),
        $bounded($sessionId, 'session_id'),
        $bounded($ip, 'ip'),
        $bounded($userAgent, 'user_agent'),
        $bounded($referer, 'referer'),
        $metadata,
    ]);

    echo json_encode([
        'success' => true,
        'event_id' => $db->lastInsertId(),
        'session_id' => $sessionId,
    ]);

} catch (PDOException $e) {
    // The message can name the database file and the schema. Log it, answer
    // with nothing an anonymous caller can learn from.
    error_log('track-event: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Database error']);
}
