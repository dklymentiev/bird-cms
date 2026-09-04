<?php

declare(strict_types=1);

/**
 * Bird CMS lead proxy -- site-level relay to a lead/analytics backend (HMAC).
 *
 * SCAFFOLD: install-site.sh copies this into the new site's real `public/`
 * (git-tracked, NOT part of the versioned engine), so it survives engine
 * upgrades and a site owner can replace it for a different vendor. The engine
 * itself stays vendor-neutral -- it ships no active lead-forwarding code.
 *
 * Browser form -> this proxy -> backend `/api/leads`. The proxy holds the
 * per-site api_secret (never reaches the browser), signs the raw JSON body with
 * HMAC-SHA256 and forwards. The backend handles persistence, attribution,
 * dedupe (request_id) and notifications.
 *
 * Accepts JSON or form-encoded input; maps to the backend contract; injects
 * consent (a transactional booking/contact submission is the consent action);
 * derives `source`; routes extra fields to `metadata`; returns a normalized
 * response carrying both `ok` and `success` (themes check either).
 *
 * Required `.env` keys (outside webroot -- the installer seeds commented
 * placeholders; until all three are set the proxy returns 503 and the form
 * should disable itself):
 *   STATIO_SITE_GUID       site identifier
 *   STATIO_API_SECRET      per-site HMAC secret
 *   STATIO_LEADS_ENDPOINT  https://<backend>/api/leads
 *
 * Default source when neither `source` nor a slugifiable `service` is present.
 */

const DEFAULT_SOURCE = 'web_form';

header('X-Robots-Tag: noindex, nofollow', true);
header('Content-Type: application/json; charset=UTF-8');

/** Emit a JSON response and stop. Always carries both `ok` and `success`. */
function lead_out(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    lead_out(405, ['ok' => false, 'success' => false, 'error' => 'method_not_allowed']);
}

$raw = file_get_contents('php://input');
if ($raw === false) {
    $raw = '';
}
if (strlen($raw) > 32768) {
    lead_out(400, ['ok' => false, 'success' => false, 'error' => 'body_too_large']);
}

// --- accept JSON or form-encoded -----------------------------------------
$ct = $_SERVER['CONTENT_TYPE'] ?? '';
$in = [];
if (stripos($ct, 'application/json') !== false || (isset($raw[0]) && $raw[0] === '{')) {
    $in = json_decode($raw, true);
    if (!is_array($in)) {
        lead_out(400, ['ok' => false, 'success' => false, 'error' => 'bad_json']);
    }
} else {
    $in = $_POST;
}

// --- load .env (no full Bird CMS bootstrap dependency) -------------------
// The docroot may symlink parts of `public/` into the engine version tree, so
// __DIR__ does not sit at a fixed depth below the site root. Climb parent
// directories until a .env carrying STATIO_SITE_GUID is found.
$siteGuid = '';
$apiSecret = '';
$endpoint = '';
$dir = __DIR__;
for ($i = 0; $i < 6; $i++) {
    $envFile = $dir . '/.env';
    if (is_readable($envFile)) {
        $contents = file_get_contents($envFile);
        if ($contents !== false && str_contains($contents, 'STATIO_SITE_GUID')) {
            foreach (preg_split('/\r?\n/', $contents) as $line) {
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                $v = trim($v, " \t\"'");
                if ($k === 'STATIO_SITE_GUID') {
                    $siteGuid = $v;
                } elseif ($k === 'STATIO_API_SECRET') {
                    $apiSecret = $v;
                } elseif ($k === 'STATIO_LEADS_ENDPOINT') {
                    $endpoint = $v;
                }
            }
            break;
        }
    }
    $parent = dirname($dir);
    if ($parent === $dir) {
        break;
    }
    $dir = $parent;
}
if ($siteGuid === '' || $apiSecret === '' || $endpoint === '') {
    // Not provisioned yet -- the form partial treats 503 as "disable myself".
    lead_out(503, [
        'ok' => false,
        'success' => false,
        'error' => 'tracking_not_configured',
        'hint' => 'Set STATIO_SITE_GUID, STATIO_API_SECRET, STATIO_LEADS_ENDPOINT in .env.',
    ]);
}

$g = static fn(string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';

// --- validate contact identity -------------------------------------------
$email = $g('email');
$phone = $g('phone');
if ($email === '' && $phone === '') {
    lead_out(400, ['ok' => false, 'success' => false, 'error' => 'email_or_phone_required']);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    lead_out(400, ['ok' => false, 'success' => false, 'error' => 'invalid_email']);
}

// --- source: explicit slug -> slug(service) -> default -------------------
$slugify = static function (string $s): string {
    $s = preg_replace('/[^a-z0-9]+/', '_', strtolower($s)) ?? '';
    $s = trim($s, '_');
    return ($s !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $s)) ? substr($s, 0, 64) : '';
};
$source = $slugify($g('source'));
if ($source === '') {
    $source = $slugify($g('service'));
}
if ($source === '') {
    $source = DEFAULT_SOURCE;
}

// --- request_id: browser may supply; else generate UUID v4 ---------------
$requestId = $g('request_id');
if (!preg_match('/^[0-9a-fA-F-]{36}$/', $requestId)) {
    $requestId = sprintf(
        '%08x-%04x-4%03x-%04x-%012x',
        random_int(0, 0xffffffff),
        random_int(0, 0xffff),
        random_int(0, 0xfff),
        random_int(0x8000, 0xbfff),
        random_int(0, 0xffffffffffff),
    );
}

// --- everything beyond the known top-level keys -> metadata --------------
$known = ['email', 'phone', 'name', 'message', 'source', 'service', 'request_id', 'consent', '_h', 'site_guid'];
$metadata = [];
foreach ($in as $k => $v) {
    if (in_array($k, $known, true) || !is_scalar($v)) {
        continue;
    }
    $sv = trim((string) $v);
    if ($sv !== '') {
        $metadata[(string) $k] = mb_substr($sv, 0, 500);
    }
}
if ($g('service') !== '') {
    $metadata['service'] = mb_substr($g('service'), 0, 200);
}

$payload = [
    'site_guid'  => $siteGuid,
    'request_id' => $requestId,
    'consent'    => true, // transactional booking/contact submission = consent
    'source'     => $source,
];
if ($email !== '') {
    $payload['email'] = $email;
}
if ($phone !== '') {
    $payload['phone'] = mb_substr($phone, 0, 32);
}
if ($g('name') !== '') {
    $payload['name'] = mb_substr($g('name'), 0, 200);
}
if ($g('message') !== '') {
    $payload['message'] = mb_substr($g('message'), 0, 4000);
}
if ($metadata !== []) {
    $payload['metadata'] = $metadata;
}
$hp = $g('_h');
if ($hp !== '') {
    $payload['_h'] = $hp; // honeypot forwarded; non-empty => backend silently drops
}

$body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($body === false) {
    lead_out(500, ['ok' => false, 'success' => false, 'error' => 'encode_failed']);
}
$signature = 'sha256=' . hash_hmac('sha256', $body, $apiSecret);

$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-Statio-Signature: ' . $signature,
    ],
]);
$resp = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($resp === false || $code === 0) {
    lead_out(502, ['ok' => false, 'success' => false, 'error' => 'tracking_unreachable']);
}

$decoded = json_decode((string) $resp, true);
$ok = is_array($decoded) && (($decoded['ok'] ?? false) === true);
lead_out($code === 200 ? 200 : $code, [
    'ok'        => $ok,
    'success'   => $ok,
    'lead_id'   => is_array($decoded) ? ($decoded['lead_id'] ?? null) : null,
    'duplicate' => is_array($decoded) ? ($decoded['duplicate'] ?? false) : false,
    'error'     => is_array($decoded) ? ($decoded['error'] ?? null) : 'bad_upstream',
]);
