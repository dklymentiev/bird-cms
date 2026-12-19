#!/usr/bin/env bash
#
# Bounded reproduction for the unauthenticated analytics-growth report
# (Ahmet Eren Yay, 2026-09-04). Mirrors his poc_bounded.sh: one anonymous
# event, a 65-request burst against a policy of 60 per 60 seconds, and one
# oversized metadata value.
#
# It asserts the FIXED behaviour, so it fails on an unpatched tree. That is
# the point: it was run against the vulnerable code first and seen to fail.
#
# Runs against a throwaway copy of the site on PHP's built-in server. It
# never touches a real deployment: the target is hardcoded to loopback and
# the copy is deleted on exit.
#
#   docker run --rm -v "$PWD":/app -w /app php:8.3-cli-alpine \
#       sh tests/security/track-event-growth.sh

set -u

PORT=8123
BASE="http://127.0.0.1:${PORT}"
SITE=/tmp/bird-track-event-repro
MARKER="repro-$$-$(date +%s)"
BURST=65          # policy is 60 per 60s, so 65 must not all be accepted
BIG=262144        # 256 KiB of metadata padding, as in the report

fail=0
note() { printf '%s\n' "$*"; }
check() {
    local label="$1" expected="$2" actual="$3"
    if [ "$expected" = "$actual" ]; then
        printf '  [OK]   %-46s %s\n' "$label" "$actual"
    else
        printf '  [FAIL] %-46s expected %s, got %s\n' "$label" "$expected" "$actual"
        fail=1
    fi
}

cleanup() {
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null
    rm -rf "$SITE"
}
trap cleanup EXIT

# ---------------------------------------------------------------- fixture
rm -rf "$SITE"
mkdir -p "$SITE"
cp -r app bootstrap.php config content public storage templates themes vendor "$SITE/" 2>/dev/null
rm -rf "$SITE/storage/analytics"
mkdir -p "$SITE/storage/analytics"

# The repository is not itself a runnable site: config/app.php is materialized
# at install time from the shipped template, and without it bootstrap.php
# throws. A PHP fatal still answers 200 on the built-in server, so skipping
# this step produces 65 "accepted" events that never reached the endpoint.
# That is not a hypothetical -- it is what the first run of this script did.
[ -f "$SITE/config/app.php" ] || cp templates/config-app.php.example "$SITE/config/app.php"
[ -f "$SITE/config/categories.php" ] || cp templates/config-categories.php.example "$SITE/config/categories.php"

# The limiter keys on the client IP and honours forwarding headers only from
# a trusted proxy. The built-in server is the peer, so loopback must be
# trusted for the burst to land in one bucket the way it would behind nginx.
cat > "$SITE/.env" <<ENV
APP_KEY=$(php -r 'echo bin2hex(random_bytes(32));')
RATE_LIMIT_ENABLED=true
TRUSTED_PROXIES=127.0.0.1,::1
ENV

php -S "127.0.0.1:${PORT}" -t "$SITE/public" >/dev/null 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 40); do
    curl -s -o /dev/null --max-time 1 "$BASE/api/track-event.php" && break
    sleep 0.25
done

DB="$SITE/storage/analytics/visits.db"
BODY=/tmp/bird-track-event-body.json

# The oversized case is a quarter of a megabyte, which does not fit in argv.
# Every request therefore goes through a file, so the small and the large
# case travel the same path and one of them cannot silently not happen.
post() {
    printf '%s' "$1" > "$BODY"
    post_file
}

# Returns the status code, and leaves the response in $RESP. A PHP fatal
# error is served as 200 with an HTML body, so the status alone cannot tell
# "the endpoint accepted this" from "the endpoint never ran". Callers that
# care about acceptance must look at $RESP too, via accepted().
RESP=/tmp/bird-track-event-resp
post_file() {
    curl -s -o "$RESP" -w '%{http_code}' --max-time 20 \
        -X POST "$BASE/api/track-event.php" \
        -H 'Content-Type: application/json' \
        --data-binary "@$BODY"
}
accepted() { grep -q '"success":true' "$RESP" 2>/dev/null; }
crashed()  { grep -qi 'Fatal error\|Uncaught' "$RESP" 2>/dev/null; }
dbsize() { [ -f "$DB" ] && wc -c < "$DB" | tr -d ' ' || echo 0; }

note "== bounded reproduction: POST /api/track-event.php"
note "   target $BASE (loopback only), marker $MARKER"
note ""

# ------------------------------------------------- 1. one anonymous event
first=$(post "{\"event\":\"cta_click\",\"page\":\"/${MARKER}/first\",\"meta\":{}}")
check "anonymous single event is accepted" "200" "$first"
if crashed; then
    note "  ABORT: the endpoint did not run. First 3 lines of the response:"
    head -3 "$RESP" | sed 's/^/    /'
    exit 2
fi
if ! accepted; then
    note "  ABORT: no success body -- the stand is wrong, not the code. Response:"
    head -c 400 "$RESP" | sed 's/^/    /'
    note ""
    exit 2
fi

# The server is called over loopback, so a shortened address is 127.0.0.0.
stored_ip=$(php -r '
$db = new PDO("sqlite:" . $argv[1]);
echo $db->query("SELECT ip FROM events ORDER BY id LIMIT 1")->fetchColumn();
' "$DB" 2>/dev/null)
check "the stored address is shortened" "127.0.0.0" "$stored_ip"

# --------------------------------------------- 2. oversized metadata value
# Before the burst, on purpose. Run after it and the rate limiter answers
# first, the assertion passes on a 429, and it proves nothing about size --
# which is exactly what the first version of this script did.
before=$(dbsize)
{
    printf '{"event":"cta_click","page":"/%s/big","meta":{"pad":"' "$MARKER"
    head -c $BIG /dev/zero | tr '\0' 'A'
    printf '"}}'
} > "$BODY"
big=$(post_file)
after=$(dbsize)
note "  db allocation ${before} -> ${after} bytes"
check "256 KiB metadata is refused as too large" "413" "$big"

stored=$(php -r '
$db = new PDO("sqlite:" . $argv[1]);
$row = $db->query("SELECT COALESCE(MAX(LENGTH(metadata)),0) FROM events")->fetchColumn();
echo (int) $row;
' "$DB" 2>/dev/null || echo 0)
if [ "${stored:-0}" -le 4096 ]; then
    printf '  [OK]   %-46s %s\n' "stored metadata stays bounded" "${stored} bytes"
else
    printf '  [FAIL] %-46s %s\n' "stored metadata stays bounded" "${stored} bytes"
    fail=1
fi

# ------------------------------------------------------- 3. the 65 burst
ok_count=0
limited=0
for i in $(seq 1 $BURST); do
    code=$(post "{\"event\":\"cta_click\",\"page\":\"/${MARKER}/burst-${i}\",\"meta\":{}}")
    if [ "$code" = "200" ] && accepted; then
        ok_count=$((ok_count + 1))
    elif [ "$code" = "429" ]; then
        limited=$((limited + 1))
    fi
done
note "  burst: ${ok_count} accepted, ${limited} rate-limited, of ${BURST}"
if [ "$limited" -gt 0 ]; then
    printf '  [OK]   %-46s %s\n' "configured track policy is enforced" "${limited} refused"
else
    printf '  [FAIL] %-46s %s\n' "configured track policy is enforced" "nothing refused"
    fail=1
fi

# ------------------------------------------------------------- 4. retention
rows=$(php -r '
$db = new PDO("sqlite:" . $argv[1]);
echo (int) $db->query("SELECT COUNT(*) FROM events")->fetchColumn();
' "$DB" 2>/dev/null || echo 0)
note "  rows in events: ${rows}"

note ""
if [ "$fail" -eq 0 ]; then
    note "RESULT: endpoint is bounded."
else
    note "RESULT: endpoint is UNBOUNDED -- the report reproduces."
fi
exit $fail
