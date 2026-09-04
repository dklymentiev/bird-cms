#!/usr/bin/env bash
#
# Authenticated admin smoke test.
#
# WHY THIS EXISTS, given tests/smoke-test.sh already walks the same URLs:
# that script accepts 302 as success, and an unauthenticated request to any
# admin page is a 302 to the login form. So it reported thirteen green admin
# pages without a single one of them ever rendering. A check that cannot fail
# is not a check. This one logs in first and asserts on what came back.
#
# Each page must:
#   - answer 200
#   - contain the authenticated shell (the sign-out form, which lives in
#     themes/admin/partials/header.php and is required by every layout render)
#   - NOT contain the login form's password field, which is what you get when
#     the session was silently dropped
#
# Pages that carry state-changing controls must additionally contain a CSRF
# field. That is not decoration: the token is injected in
# App\Admin\Controller::render(), so a mistake there takes the token off every
# form at once and nothing else would notice.
#
# Usage:
#   BIRD_ADMIN_USER=... BIRD_ADMIN_PASS=... bash tests/smoke-admin.sh https://site
#
# The credentials come from the environment and are never written to disk or
# echoed. The admin is IP-restricted by default and answers 404 to everybody
# else, so run this from an allowed address (usually the host itself); the
# script says so plainly instead of reporting thirteen failures.

set -u

BASE_URL="${1:-http://localhost}"
BASE_URL="${BASE_URL%/}"
USER="${BIRD_ADMIN_USER:-}"
PASS="${BIRD_ADMIN_PASS:-}"

if [ -z "$USER" ] || [ -z "$PASS" ]; then
    echo "ERROR: set BIRD_ADMIN_USER and BIRD_ADMIN_PASS in the environment." >&2
    exit 2
fi

JAR="$(mktemp)"
BODY="$(mktemp)"
trap 'rm -f "$JAR" "$BODY"' EXIT

PASSED=0
FAILED=0
G='\033[0;32m'; R='\033[0;31m'; N='\033[0m'
ok()   { printf "${G}[OK]${N}   %s\n" "$*"; PASSED=$((PASSED + 1)); }
bad()  { printf "${R}[FAIL]${N} %s\n" "$*"; FAILED=$((FAILED + 1)); }

echo "=================================="
echo "Bird CMS admin smoke test (authenticated)"
echo "=================================="
echo "Base URL: $BASE_URL"
echo ""

# ---------------------------------------------------------------- reachable
probe=$(curl -s -o "$BODY" -w '%{http_code}' --max-time 15 "$BASE_URL/admin/login")
if [ "$probe" = "404" ]; then
    echo "The admin answers 404 from here, which is what it does for an address"
    echo "that is not in ADMIN_ALLOWED_IPS. Run this from an allowed address."
    exit 3
fi
if [ "$probe" != "200" ]; then
    echo "ERROR: GET /admin/login returned $probe, expected 200." >&2
    exit 3
fi

# ------------------------------------------------------------------- log in
# The login form is itself CSRF-protected, so the token has to be read from
# the page rather than invented.
curl -s -c "$JAR" -o "$BODY" --max-time 15 "$BASE_URL/admin/login"
TOKEN=$(grep -o 'name="_csrf" value="[^"]*"' "$BODY" | head -1 | sed 's/.*value="//; s/"$//')
if [ -z "$TOKEN" ]; then
    echo "ERROR: no _csrf field on the login page. The form contract changed." >&2
    exit 3
fi

curl -s -b "$JAR" -c "$JAR" -o /dev/null --max-time 15 \
    -X POST "$BASE_URL/admin/login" \
    --data-urlencode "_csrf=$TOKEN" \
    --data-urlencode "username=$USER" \
    --data-urlencode "password=$PASS"

# Prove the session exists before reporting on anything else, otherwise every
# page below fails for one reason and the output suggests thirteen.
code=$(curl -s -b "$JAR" -c "$JAR" -o "$BODY" -w '%{http_code}' --max-time 15 -L "$BASE_URL/admin")
if [ "$code" != "200" ] || ! grep -q 'action="/admin/logout"' "$BODY"; then
    echo "ERROR: login did not produce a session (GET /admin -> $code)." >&2
    echo "       Check BIRD_ADMIN_USER / BIRD_ADMIN_PASS." >&2
    exit 3
fi
ok "logged in as $USER"

# ------------------------------------------------------------------- pages
# path|needs_csrf
PAGES="
/admin|no
/admin/articles|no
/admin/articles/new|yes
/admin/categories|yes
/admin/pages|yes
/admin/media|yes
/admin/blacklist|no
/admin/sandbox|no
/admin/sitecheck|yes
/admin/links|yes
/admin/pagespeed|yes
/admin/settings|no
/admin/settings/general|yes
"

for row in $PAGES; do
    [ -z "$row" ] && continue
    path="${row%%|*}"
    needs_csrf="${row##*|}"

    code=$(curl -s -b "$JAR" -c "$JAR" -o "$BODY" -w '%{http_code}' --max-time 20 -L "$BASE_URL$path")

    if [ "$code" != "200" ]; then
        bad "$path -> $code"
        continue
    fi
    if grep -q 'name="password"' "$BODY"; then
        bad "$path -> 200 but it is the login form; the session was dropped"
        continue
    fi
    if ! grep -q 'action="/admin/logout"' "$BODY"; then
        bad "$path -> 200 but the admin shell did not render"
        continue
    fi
    # Assert the TOKEN, not the field name.
    #
    # The first version of this grepped for the string `_csrf`, which is in
    # the template whether or not a token reached it: a view that renders
    # `value=""` or `formData.append('_csrf', null)` still contains `_csrf`
    # and passed. Removing the token injection from Controller::render()
    # produced fourteen green lines. The token is bin2hex(random_bytes(32)),
    # so what has to be on the page is 64 hex characters next to the name.
    if [ "$needs_csrf" = "yes" ]; then
        if ! grep -q '_csrf' "$BODY"; then
            bad "$path -> renders, but has no CSRF field at all"
            continue
        fi
        # `.{0,30}` and not a "not hex" class: the gap is usually ` value="`,
        # and `value` is itself made of hex letters, so excluding them never
        # matched and every page failed.
        if ! grep -Eq "_csrf.{0,30}[0-9a-f]{64}" "$BODY"; then
            bad "$path -> has a _csrf field with no token in it"
            continue
        fi

        # And the part that actually catches the regression.
        #
        # "A token is present somewhere on the page" is not enough: the
        # sign-out form in themes/admin/partials/header.php reads
        # $_SESSION['csrf_token'] directly rather than the $csrf the view was
        # given, so a real 64-character token is on EVERY admin page whether
        # or not the page's own controls got one. Deleting the injection from
        # Controller::render() left fourteen green lines while
        # /admin/sitecheck was posting `formData.append('_csrf', null)`.
        #
        # So the assertion is inverted: no CSRF field anywhere on the page may
        # be empty or null.
        if grep -Eq "_csrf.{0,15}(null|\"\"|'')" "$BODY"; then
            bad "$path -> has a _csrf field rendered empty or null"
            continue
        fi
    fi
    ok "$path"
done

echo ""
echo "Passed: $PASSED   Failed: $FAILED"
[ "$FAILED" -eq 0 ] || exit 1
