#!/usr/bin/env bash
#
# Stand up the built release archive as a throwaway site and run the
# authenticated admin smoke against it.
#
# This answers a question no other check answers: does the thing we are about
# to deploy actually render its admin. The repository is not a runnable site
# (config/app.php is materialized at install time), the deployed sites are
# IP-restricted so nothing here can log into them, and the release archive is
# what the sites will receive. So the archive is what gets tested.
#
# Everything lives in a temp directory and is deleted on exit. Credentials are
# generated here and exist only for the life of the stand.
#
#   docker run --rm -v "$PWD":/app -w /app php:8.3-cli-alpine \
#       sh -c 'apk add --no-cache bash curl >/dev/null; bash tests/security/release-stand.sh'

set -u

VERSION="${1:-$(cat VERSION)}"
ARCHIVE="releases/bird-cms-${VERSION}.tar.gz"
PORT=8199
SITE=/tmp/bird-release-stand
PASSWORD="stand-$(date +%s)-$$"

if [ ! -f "$ARCHIVE" ]; then
    echo "ERROR: $ARCHIVE not found. Run scripts/build-release.sh first." >&2
    exit 2
fi

cleanup() {
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null
    rm -rf "$SITE"
}
trap cleanup EXIT

echo "=== release stand: $ARCHIVE"

rm -rf "$SITE"
mkdir -p "$SITE"
tar -xzf "$ARCHIVE" -C "$SITE" --strip-components=1

# A release archive is an engine, not a site: the per-site files it
# deliberately does not carry have to be supplied here.
[ -f "$SITE/config/app.php" ] || cp "$SITE/templates/config-app.php.example" "$SITE/config/app.php"
[ -f "$SITE/config/categories.php" ] || cp "$SITE/templates/config-categories.php.example" "$SITE/config/categories.php"
mkdir -p "$SITE/storage/analytics" "$SITE/content"

HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$PASSWORD")
cat > "$SITE/.env" <<ENV
APP_KEY=$(php -r 'echo bin2hex(random_bytes(32));')
SITE_URL=http://127.0.0.1:${PORT}
ADMIN_USERNAME=stand
ADMIN_PASSWORD_HASH=${HASH}
ADMIN_ALLOWED_IPS=127.0.0.1,::1
TRUSTED_PROXIES=127.0.0.1,::1
RATE_LIMIT_ENABLED=true
ANALYTICS_RETENTION_VISITS=50000
ENV

php -S "127.0.0.1:${PORT}" -t "$SITE/public" >/tmp/bird-release-stand.log 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 40); do
    curl -s -o /dev/null --max-time 1 "http://127.0.0.1:${PORT}/admin/login" && break
    sleep 0.25
done

BIRD_ADMIN_USER=stand BIRD_ADMIN_PASS="$PASSWORD" \
    bash tests/smoke-admin.sh "http://127.0.0.1:${PORT}"
rc=$?

if [ $rc -ne 0 ]; then
    echo ""
    echo "--- last 20 lines of the stand's server log ---"
    tail -20 /tmp/bird-release-stand.log
fi
exit $rc
