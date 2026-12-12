#!/usr/bin/env bash
# scripts/check.sh — syntax + guardrail checks for craft/.
# Usage: scripts/check.sh   (from anywhere; exits non-zero on any failure)
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CRAFT="$ROOT/craft"
errors=0

fail() { echo "FAIL: $*"; errors=$((errors + 1)); }
rel() { echo "${1#"$ROOT"/}"; }

command -v php  >/dev/null || { echo "php not found";  exit 2; }
command -v node >/dev/null || { echo "node not found"; exit 2; }

echo "== php -l ($(php -r 'echo PHP_VERSION;'))"
php_count=0
while IFS= read -r -d '' f; do
    php_count=$((php_count + 1))
    out="$(php -l "$f" 2>&1)" || fail "php -l $(rel "$f"): $out"
done < <(find "$CRAFT" -name '*.php' -not -path '*/vendor/*' -not -path '*/node_modules/*' -print0 | sort -z)
echo "   $php_count PHP files: no syntax errors unless listed above"

echo "== node --check ($(node --version))"
js_count=0
while IFS= read -r -d '' f; do
    js_count=$((js_count + 1))
    out="$(node --check "$f" 2>&1)" || fail "node --check $(rel "$f"): $out"
done < <(find "$CRAFT/assets/js" -name '*.js' -not -path '*/vendor/*' -print0 | sort -z)
echo "   $js_count JS files: no syntax errors unless listed above"

echo "== guardrails"

# 1. Every api/, admin/, cron/ entry script loads the shared bootstrap or defines ABSPATH
#    (config.php exits silently without it).
while IFS= read -r -d '' f; do
    grep -qE "includes/bootstrap\.php|define\(\s*'ABSPATH'" "$f" \
        || fail "$(rel "$f") neither requires includes/bootstrap.php nor defines ABSPATH"
done < <(find "$CRAFT/api" "$CRAFT/admin" "$CRAFT/cron" -name '*.php' -not -path '*/admin/templates/*' -print0)
echo "   [1] bootstrap/ABSPATH in api/admin/cron"

# 2. No JS calls a bare /api/ path (the app lives under /craft/; use API_BASE).
if hits="$(grep -nE "[\"'\`]/api/" -r "$CRAFT/assets/js" --include='*.js')"; then
    fail "bare /api/ path in JS:"$'\n'"$hits"
fi
echo "   [2] no bare /api/ paths in JS"

# 3. No PHP logs raw CSRF tokens.
if hits="$(grep -nE "error_log\(.*(csrf_token|\\\$token|\\\$csrfToken|Token=)" -r "$CRAFT" --include='*.php' | grep -v '/vendor/')"; then
    fail "PHP logs CSRF token values:"$'\n'"$hits"
fi
echo "   [3] no CSRF token values in error_log"

# 4. The deploy script never uploads the server encryption key or live config.
for pattern in '.encryption_key' 'config.php' 'db-config.php' '*.sql' 'config.docker.php' 'docker' 'docker-compose.yml'; do
    grep -qF -- "--exclude=\"$pattern\"" "$CRAFT/upload-and-refresh.cmd" \
        || fail "upload-and-refresh.cmd does not exclude $pattern"
done
echo "   [4] upload-and-refresh.cmd excludes secrets, live dumps and docker files"

# 5. No CDN URL floats on @latest.
if hits="$(grep -nE "@latest" -r "$CRAFT" --include='*.php' --include='*.js' --include='*.html' | grep -v '/vendor/')"; then
    fail "CDN URL pinned to @latest:"$'\n'"$hits"
fi
echo "   [5] no @latest CDN URLs"

# 6. No runtime schema changes from web/cron endpoints (DDL lives in database/migrations/).
if hits="$(grep -nEi "(ALTER|CREATE) TABLE" -r "$CRAFT/api" "$CRAFT/admin" "$CRAFT/cron" --include='*.php')"; then
    fail "runtime DDL in a web/cron endpoint:"$'\n'"$hits"
fi
echo "   [6] no runtime DDL in api/admin/cron"

# 7. chains has no 'type' column; it is chain_type.
if hits="$(grep -nE "chains\.type|c\.type\b|SELECT type FROM chains" -r "$CRAFT" --include='*.php')"; then
    fail "query uses chains.type (column is chain_type):"$'\n'"$hits"
fi
echo "   [7] no chains.type queries"

# 8. No guessed token-price fallbacks in fee/price code.
if hits="$(grep -nE "usd\s*\|\|\s*100|\* 100\)\.toFixed|: 100; // Default" -r "$CRAFT/assets/js" "$CRAFT/cron" "$CRAFT/api")"; then
    fail "guessed price fallback:"$'\n'"$hits"
fi
echo "   [8] no guessed \$100 price fallbacks"

# 9. The Step 3 contract dropdown is driven by available_contracts (per chain + tier),
#    never by a hardcoded, chain-blind list the server can reject.
PAGE="$CRAFT/coins/create-crypto-token.php"
if grep -nE "contractOptions|\{ value: '(BASIC|ADVANCED|PREMIUM)_[A-Z0-9_]+'" "$PAGE"; then
    fail "create-crypto-token.php has a hardcoded contract list (use available_contracts)"
fi
grep -q "FROM available_contracts" "$PAGE" \
    || fail "create-crypto-token.php does not read available_contracts"
grep -q "available_contracts" "$PAGE" && grep -q "CoinCrafterData.available_contracts" "$PAGE" \
    || fail "updateContractOptions does not read CoinCrafterData.available_contracts"
echo "   [9] contract dropdown is DB-driven (no hardcoded contractOptions)"

# 10. Testnet parity: the migration and the seed both copy mainnet contracts onto every EVM testnet.
for f in "$CRAFT/database/migrations/2026-12-12-fix-deployments-and-fees.sql" "$CRAFT/database/seed-data.sql"; do
    for pair in "'BASESEP' AS testnet_id, 'BASE'" "'SEPOLIA', 'ETH'" "'BNBTEST', 'BNB'" "'FUJI', 'AVAX'"; do
        grep -qF -- "$pair" "$f" || fail "$(rel "$f") missing testnet parity row: $pair"
    done
done
echo "   [10] EVM testnets mirror their mainnet contracts"

# 11. Every public/admin HTML page declares a favicon (no /favicon.ico 404).
for f in "$CRAFT/coins/create-crypto-token.php" "$CRAFT/install.php" "$CRAFT"/admin/{login,dashboard,settings,deployment-history,database-management}.php; do
    grep -q 'rel="icon"' "$f" || fail "$(rel "$f") has no <link rel=\"icon\">"
done
[ -f "$CRAFT/assets/images/favicon.svg" ] || fail "assets/images/favicon.svg is missing"
echo "   [11] favicon on every page"

echo
if [ "$errors" -gt 0 ]; then
    echo "check.sh: $errors error(s)"
    exit 1
fi
echo "check.sh: 0 errors"
