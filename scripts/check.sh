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

# 12. Solana base58 values (signatures, mints, wallets) are case-sensitive: never lowercased.
DEPLOY="$CRAFT/api/deploy-token.php"
# A hash may only be lowercased in an EVM-only spot: within 8 lines after the Solana branch returned.
while IFS= read -r line; do
    n="$(echo "$line" | cut -d: -f1)"
    grep -nE 'return (\$hash;|assertSolanaMintSucceeded)' "$DEPLOY" \
        | awk -F: -v n="$n" '$1 < n && n - $1 <= 8 { ok = 1 } END { exit !ok }' \
        || fail "deploy-token.php:$n lowercases a tx hash outside an EVM-only branch"
done < <(grep -nE 'strtolower\(.*(fee_tx_hash|transaction_hash|donation_tx_hash|\$hash)' "$DEPLOY")
grep -q "return \$hash;" "$DEPLOY" && grep -q "function normalizeTxHash" "$DEPLOY" \
    || fail "deploy-token.php has no case-preserving normalizeTxHash() for Solana"
if grep -n "strtolower" "$CRAFT/includes/solana.php"; then
    fail "includes/solana.php must not lowercase base58 values"
fi
if hits="$(grep -nE "(signature|transaction_hash|mint|contract_address)[A-Za-z_]*\??\.toLowerCase\(" "$CRAFT/assets/js/deployment-manager.js" "$ROOT/scripts/solana/entry.mjs")"; then
    fail "JS lowercases a Solana signature or address:"$'\n'"$hits"
fi
for f in "$CRAFT/database/schema-safe.sql" "$CRAFT/database/migrations/2026-12-12-solana-devnet.sql"; do
    [ "$(grep -cE "(transaction_hash|donation_tx_hash|platform_fee_tx_hash|fee_tx_hash).*(varchar|VARCHAR)\(100\).*utf8mb4_bin" "$f")" -ge 4 ] \
        || fail "$(rel "$f") does not make all 4 hash columns VARCHAR(100) utf8mb4_bin"
done
echo "   [12] Solana signatures/addresses keep their case; hash columns fit 88-char base58"

# 13. The local Solana bundle is committed, generated, and (when deps are installed) current.
BUNDLE="$CRAFT/assets/js/solana.bundle.js"
if [ ! -f "$BUNDLE" ]; then
    fail "assets/js/solana.bundle.js is missing (node scripts/build-solana-bundle.mjs)"
else
    head -c 200 "$BUNDLE" | grep -q "Generated by scripts/build-solana-bundle.mjs" || fail "solana.bundle.js has no generated-by banner"
    grep -q "var CoinCrafterSolana=" "$BUNDLE" || fail "solana.bundle.js does not define CoinCrafterSolana"
    if [ -d "$CRAFT/node_modules/@solana/web3.js" ]; then
        node "$ROOT/scripts/build-solana-bundle.mjs" --check >/dev/null || fail "solana.bundle.js is stale (node scripts/build-solana-bundle.mjs)"
    fi
fi
if grep -nE "<script[^>]+solana" "$CRAFT/coins/create-crypto-token.php"; then
    fail "create-crypto-token.php loads Solana scripts eagerly (frontend.js loads the bundle on demand)"
fi
echo "   [13] solana.bundle.js present, generated, loaded on demand"

# 14. Solana mainnet stays gated until Devnet is signed off; only the Basic templates mint.
grep -qF "const CC_SOL_ENABLED_CHAINS = ['SOLDEV'];" "$CRAFT/includes/solana.php" \
    || fail "CC_SOL_ENABLED_CHAINS must be exactly ['SOLDEV'] (SOL mainnet is coming soon)"
grep -q "cc_sol_chain_enabled" "$CRAFT/coins/create-crypto-token.php" && grep -q "cc_sol_chain_enabled" "$DEPLOY" \
    || fail "page and deploy API must both gate Solana chains with cc_sol_chain_enabled()"
echo "   [14] SOL mainnet gated; SOLDEV live"

# 15. Solana unit tests (PHP always; JS when craft/node_modules is installed).
php "$ROOT/scripts/tests/solana-verify.test.php" >/tmp/cc-sol-php.$$ 2>&1 || { cat /tmp/cc-sol-php.$$; fail "scripts/tests/solana-verify.test.php failed"; }
echo "   [15] $(tail -1 /tmp/cc-sol-php.$$) (PHP Solana verification)"
rm -f /tmp/cc-sol-php.$$
if [ -d "$CRAFT/node_modules/@solana/spl-token" ]; then
    node "$ROOT/scripts/tests/solana-bundle.test.mjs" >/tmp/cc-sol-js.$$ 2>&1 || { cat /tmp/cc-sol-js.$$; fail "scripts/tests/solana-bundle.test.mjs failed"; }
    echo "   [15] $(tail -1 /tmp/cc-sol-js.$$) (JS Solana bundle)"
    rm -f /tmp/cc-sol-js.$$
else
    echo "   [15] JS Solana bundle tests skipped (cd craft && npm ci)"
fi

# 16. No dead Polygon RPC (polygon-rpc.com answers HTTP 401) in active seed/config/code.
if hits="$(grep -rnF "polygon-rpc.com" "$CRAFT" --include='*.php' --include='*.js' --include='*.sql' --include='*.json' \
        | grep -v -E '/(vendor|node_modules)/|solana\.bundle\.js|/database/migrations/|/includes/chain-rpc\.php:')"; then
    fail "dead polygon-rpc.com RPC still referenced:"$'\n'"$hits"
fi
if grep -nE "data-seed-prebsc|infura\.io/v3/(YOUR_INFURA_KEY|\{INFURA_KEY\})" "$CRAFT/database/seed-data.sql" "$CRAFT/install.php" "$CRAFT/database/seed-options.php"; then
    fail "seed/installer still writes a dead BNB Testnet RPC or an Infura placeholder"
fi
echo "   [16] no dead polygon-rpc.com / data-seed-prebsc / Infura placeholder RPCs"

# 17. The Admin Infura key never reaches public HTML.
if grep -nE "infura_api_key|infuraApiKey|YOUR_INFURA_KEY" "$PAGE"; then
    fail "create-crypto-token.php reads or substitutes the Infura key (browser gets cc_public_rpc_url only)"
fi
grep -q "cc_public_rpc_url(\$chain)" "$PAGE" || fail "create-crypto-token.php does not pass chains through cc_public_rpc_url()"
echo "   [17] Infura key stays server-side"

# 18. Polygon Amoy + POL pricing are wired in seed, migration and estimate-gas.php.
MIG1="$CRAFT/database/migrations/2026-12-12-phase1-rpcs-amoy-fees.sql"
for f in "$CRAFT/database/seed-data.sql" "$MIG1"; do
    grep -qzE "'AMOY'[^;]*'0x13882'[^;]*'POL'" "$f" || fail "$(rel "$f") does not define AMOY (0x13882, POL)"
    grep -qE "SELECT 'AMOY', 'POLY'|SELECT 'AMOY', src\.tier_id" "$f" || fail "$(rel "$f") has no AMOY <- POLY contract parity"
done
grep -qE "'POL' => 'polygon-ecosystem-token'" "$CRAFT/api/estimate-gas.php" || fail "estimate-gas.php does not map POL to polygon-ecosystem-token"
if grep -n "matic-network" -r "$CRAFT/api" "$CRAFT/cron" "$CRAFT/assets/js" --include='*.php' --include='*.js' | grep -v solana.bundle.js; then
    fail "stale matic-network CoinGecko id (POL is polygon-ecosystem-token)"
fi
echo "   [18] AMOY + POL + polygon-ecosystem-token"

# 19. The 25% total-tax cap is enforced in the browser and on the server, before any fee.
grep -q "ccTotalTaxError(formData.template_id" "$CRAFT/assets/js/deployment-manager.js" \
    || fail "deployment-manager.js validateFormData does not check the 25% total tax"
grep -q "cc_check_total_tax(\$templateId" "$DEPLOY" || fail "deploy-token.php does not check the 25% total tax"
grep -q "CC_MAX_TOTAL_TAX_BPS = 2500" "$CRAFT/includes/tax-limits.php" || fail "includes/tax-limits.php must cap total tax at 2500 bps"
echo "   [19] total tax <= 25% (client + server)"

# 20. Cron: no deprecated VALUES() upserts, no required Infura key.
if grep -nE "VALUES\s*\(\s*[a-z_]+\s*\)" "$CRAFT/cron/update-gas-prices.php"; then
    fail "cron/update-gas-prices.php uses deprecated VALUES(col) in ON DUPLICATE KEY UPDATE (use a row alias)"
fi
if grep -n "Infura API key not found" "$CRAFT/cron/update-gas-prices.php"; then
    fail "cron/update-gas-prices.php still requires an Infura key"
fi
echo "   [20] cron upserts use a row alias; no Infura key required"

# 21. Testnets store no platform fee revenue.
grep -qF "return ['usd' => 0.0, 'amount' => '0'];" "$DEPLOY" || fail "deploy-token.php must quote \$0 on testnets"
echo "   [21] testnet deployments record \$0 platform fee"

# 22. Tax-cap and RPC unit tests (PHP + JS share includes/tax-limits.php).
php "$ROOT/scripts/tests/tax-and-rpc.test.php" >/tmp/cc-tax-php.$$ 2>&1 || { cat /tmp/cc-tax-php.$$; fail "scripts/tests/tax-and-rpc.test.php failed"; }
echo "   [22] $(tail -1 /tmp/cc-tax-php.$$) (PHP tax cap + RPC)"
node "$ROOT/scripts/tests/tax-cap.test.mjs" >/tmp/cc-tax-js.$$ 2>&1 || { cat /tmp/cc-tax-js.$$; fail "scripts/tests/tax-cap.test.mjs failed"; }
echo "   [22] $(tail -1 /tmp/cc-tax-js.$$) (JS tax cap)"
rm -f /tmp/cc-tax-php.$$ /tmp/cc-tax-js.$$

echo
if [ "$errors" -gt 0 ]; then
    echo "check.sh: $errors error(s)"
    exit 1
fi
echo "check.sh: 0 errors"
