#!/usr/bin/env bash
#
# Walk every URL the site publishes in its own sitemap and check it answers.
#
# The existing smoke test covers fourteen fixed paths, thirteen of them in the
# admin. The part of the site that visitors and search engines actually see
# was covered by nothing: klymentiev.com alone publishes 136 URLs, and an
# engine upgrade that broke one template would take out a whole section
# without any test noticing.
#
# The sitemap is the right source because the site generates it from its own
# content, so this cannot drift out of date the way a hardcoded list would.
#
# A redirect is followed and judged by where it lands: a 301 to a working page
# is fine, a 301 into a 404 is not, and only checking the first hop would call
# the second one green.
#
# Usage:
#   bash tests/smoke-sitemap.sh https://site [max_urls]
#
# Read-only: it issues GETs and asserts on status codes. Safe against
# production, though it is one request per URL, so pace it if the site is
# behind an aggressive rate limit.

set -u

BASE_URL="${1:-http://localhost}"
BASE_URL="${BASE_URL%/}"
MAX="${2:-0}"          # 0 = no limit

PASSED=0
FAILED=0
G='\033[0;32m'; R='\033[0;31m'; N='\033[0m'

echo "=================================="
echo "Bird CMS sitemap smoke test"
echo "=================================="
echo "Base URL: $BASE_URL"
echo ""

MAP="$(mktemp)"
trap 'rm -f "$MAP"' EXIT

code=$(curl -s -o "$MAP" -w '%{http_code}' --max-time 20 "$BASE_URL/sitemap.xml")
if [ "$code" != "200" ]; then
    echo "ERROR: GET /sitemap.xml returned $code, expected 200." >&2
    exit 2
fi

URLS=$(grep -o '<loc>[^<]*</loc>' "$MAP" | sed 's|<loc>||; s|</loc>||')
TOTAL=$(printf '%s\n' "$URLS" | grep -c . )

if [ "$TOTAL" -eq 0 ]; then
    echo "ERROR: the sitemap parsed to zero URLs. Either it is empty or the" >&2
    echo "       format changed and this test is now blind." >&2
    exit 2
fi

echo "URLs in sitemap: $TOTAL"
[ "$MAX" -gt 0 ] && echo "Checking first $MAX"
echo ""

n=0
for url in $URLS; do
    n=$((n + 1))
    if [ "$MAX" -gt 0 ] && [ "$n" -gt "$MAX" ]; then
        break
    fi

    read -r code final < <(curl -s -o /dev/null -L --max-time 20 \
        -w '%{http_code} %{url_effective}' "$url")

    if [ "$code" = "200" ]; then
        PASSED=$((PASSED + 1))
    else
        printf "${R}[FAIL]${N} %s -> %s" "$url" "$code"
        [ "$final" != "$url" ] && printf " (landed on %s)" "$final"
        printf "\n"
        FAILED=$((FAILED + 1))
    fi
done

echo ""
printf "${G}Passed:${N} %s   " "$PASSED"
if [ "$FAILED" -gt 0 ]; then
    printf "${R}Failed: %s${N}\n" "$FAILED"
    exit 1
fi
printf "Failed: 0\n"
