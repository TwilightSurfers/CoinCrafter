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

# php -l exits 0 on compile-time deprecations (e.g. PHP 8.4 implicitly nullable parameters),
# so the output is checked too: any Deprecated/Warning/Notice line is a failure.
PHP_STRICT=(php -d error_reporting=E_ALL -d display_errors=1 -d display_startup_errors=1)
php_diag='(Deprecated|Warning|Notice|Fatal error|Parse error):'
lint_php() {
    local f="$1" out
    out="$("${PHP_STRICT[@]}" -l "$f" 2>&1)" || { fail "php -l $(rel "$f"): $out"; return; }
    if echo "$out" | grep -qE "$php_diag"; then fail "php -l $(rel "$f"): $out"; fi
}
echo "== php -l, E_ALL ($(php -r 'echo PHP_VERSION;'))"
php_count=0
while IFS= read -r -d '' f; do
    php_count=$((php_count + 1))
    lint_php "$f"
done < <(find "$CRAFT" "$ROOT/scripts" -name '*.php' -not -path '*/vendor/*' -not -path '*/node_modules/*' -print0 | sort -z)
echo "   $php_count PHP files (craft/ + scripts/): no syntax errors or deprecations unless listed above"
if [ -d "$CRAFT/vendor" ]; then
    vendor_count=0
    while IFS= read -r -d '' f; do
        vendor_count=$((vendor_count + 1))
        lint_php "$f"
    done < <(find "$CRAFT/vendor" -name '*.php' -print0 | sort -z)
    echo "   $vendor_count vendor PHP files: no syntax errors or deprecations unless listed above"
fi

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

# 14. Solana Devnet and mainnet are live; the faucet tip is Devnet-only.
grep -qF "const CC_SOL_ENABLED_CHAINS = ['SOLDEV', 'SOL'];" "$CRAFT/includes/solana.php" \
    || fail "CC_SOL_ENABLED_CHAINS must be exactly ['SOLDEV', 'SOL']"
grep -qE "faucet_url'\] = .*is_testnet" "$CRAFT/coins/create-crypto-token.php" \
    || fail "create-crypto-token.php must offer the Solana faucet tip on testnets only"
grep -q "cc_sol_chain_enabled" "$CRAFT/coins/create-crypto-token.php" && grep -q "cc_sol_chain_enabled" "$DEPLOY" \
    || fail "page and deploy API must both gate Solana chains with cc_sol_chain_enabled()"
echo "   [14] SOL + SOLDEV live; faucet tip on Devnet only"

# 15. Solana unit tests (PHP always; JS when craft/node_modules is installed).
"${PHP_STRICT[@]}" "$ROOT/scripts/tests/solana-verify.test.php" >/tmp/cc-sol-php.$$ 2>&1 || { cat /tmp/cc-sol-php.$$; fail "scripts/tests/solana-verify.test.php failed"; }
grep -qE "$php_diag" /tmp/cc-sol-php.$$ && fail "scripts/tests/solana-verify.test.php printed PHP diagnostics under E_ALL"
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
if grep -nE "data-seed-prebsc|infura\.io/v3/(YOUR_INFURA_KEY|\{INFURA_KEY\})" "$CRAFT/database/seed-data.sql" "$CRAFT/install.php"; then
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
"${PHP_STRICT[@]}" "$ROOT/scripts/tests/tax-and-rpc.test.php" >/tmp/cc-tax-php.$$ 2>&1 || { cat /tmp/cc-tax-php.$$; fail "scripts/tests/tax-and-rpc.test.php failed"; }
grep -qE "$php_diag" /tmp/cc-tax-php.$$ && fail "scripts/tests/tax-and-rpc.test.php printed PHP diagnostics under E_ALL"
echo "   [22] $(tail -1 /tmp/cc-tax-php.$$) (PHP tax cap + RPC)"
node "$ROOT/scripts/tests/tax-cap.test.mjs" >/tmp/cc-tax-js.$$ 2>&1 || { cat /tmp/cc-tax-js.$$; fail "scripts/tests/tax-cap.test.mjs failed"; }
echo "   [22] $(tail -1 /tmp/cc-tax-js.$$) (JS tax cap)"
rm -f /tmp/cc-tax-php.$$ /tmp/cc-tax-js.$$

# 23. No dead form fields: the deployer wallet is always the owner, and ERC20Pausable's pause
#     control is built in (no constructor switch), so neither field may come back.
if hits="$(grep -ln '"owner_wallet"' "$CRAFT"/contracts/json-options/EVM_*.json)"; then
    fail "EVM form still has an owner_wallet field (no constructor reads it):"$'\n'"$hits"
fi
if hits="$(grep -rn "pausable_option" "$CRAFT" --include='*.json' --include='*.js' --include='*.php' | grep -v -E '/(vendor|node_modules)/')"; then
    fail "pausable_option is a dead field name:"$'\n'"$hits"
fi
"${PHP_STRICT[@]}" "$ROOT/scripts/tests/forms-and-artifacts.test.php" >/tmp/cc-forms.$$ 2>&1 || { grep -v '^PASS' /tmp/cc-forms.$$; fail "scripts/tests/forms-and-artifacts.test.php failed"; }
grep -qE "$php_diag" /tmp/cc-forms.$$ && fail "scripts/tests/forms-and-artifacts.test.php printed PHP diagnostics under E_ALL"
echo "   [23] $(tail -1 /tmp/cc-forms.$$) (forms <-> constructors <-> artifacts)"
rm -f /tmp/cc-forms.$$

# 24. Honest Premium labels: no discontinued BUSD, no claim of OpenZeppelin imports or
#     strict ERC-4626 in names users see.
if hits="$(grep -n "BUSD" "$CRAFT/database/seed-data.sql" "$CRAFT"/contracts/json-options/*.json "$PAGE")"; then
    fail "active template text still mentions BUSD:"$'\n'"$hits"
fi
if hits="$(grep -nE "'(OpenZeppelin Governor|ERC-4626)'" "$CRAFT/database/seed-data.sql"; grep -nE '"contract_name": "(OpenZeppelin Governor|ERC-4626)"' "$CRAFT"/contracts/json-options/*.json)"; then
    fail "Premium template still named as a standard it does not implement:"$'\n'"$hits"
fi
echo "   [24] honest Premium names (no BUSD / OpenZeppelin / strict ERC-4626 claims)"

# 25. Premium EVM templates are live on testnets and (Phase 4) on every EVM mainnet.
MIG2="$CRAFT/database/migrations/2026-12-12-phase2-premium-testnets-and-cleanup.sql"
[ -f "$MIG2" ] || fail "missing $(rel "$MIG2")"
grep -q "06-migration-2026-12-12-phase2.sql" "$ROOT/docker-compose.yml" || fail "docker-compose.yml does not load the Phase 2 migration (initdb 06)"
MIG4="$CRAFT/database/migrations/2026-12-12-phase4-mainnet-premium-and-solana.sql"
[ -f "$MIG4" ] || fail "missing $(rel "$MIG4")"
grep -q "07-migration-2026-12-12-phase4.sql" "$ROOT/docker-compose.yml" || fail "docker-compose.yml does not load the Phase 4 migration (initdb 07)"
grep -qF "database/migrations/2026-12-12-phase4-mainnet-premium-and-solana.sql" "$CRAFT/install.php" || fail "install.php does not apply the Phase 4 migration"
if hits="$(grep -n "COMING_SOON" "$CRAFT/database/seed-data.sql" "$MIG4" | grep -E "'PREMIUM'|SOL")"; then
    fail "a mainnet Premium or Solana row is still COMING_SOON:"$'\n'"$hits"
fi
# The block shapes and the 6 x 5 coverage are asserted by forms-and-artifacts.test.php ([23]).
# install.php seeds from the same files, in the same order, as docker-compose initdb 02-07.
compose_files="$(grep -oE "craft/database/[^:]+\.sql:/docker-entrypoint-initdb\.d/0[2-9]" "$ROOT/docker-compose.yml" | sed -E 's#^craft/##; s#:.*##')"
install_files="$(sed -n "/const CC_INSTALL_SQL_FILES/,/];/p" "$CRAFT/install.php" | grep -oE "database/[^']+\.sql")"
[ -n "$install_files" ] && [ "$compose_files" = "$install_files" ] \
    || fail "install.php CC_INSTALL_SQL_FILES differs from docker-compose.yml initdb 02-07"
echo "   [25] Premium ACTIVE on testnets + mainnets (Phase 4 migration in docker + installer, same order)"

# 26. CORS: APIs are same-origin only (no reflected Origin, no bare-host ACAO, no credentials).
if hits="$(grep -rnE "Access-Control-Allow-(Origin|Credentials)|HTTP_ORIGIN" "$CRAFT/api" "$CRAFT/admin" "$CRAFT/includes" --include='*.php')"; then
    fail "CORS headers in a same-origin API:"$'\n'"$hits"
fi
echo "   [26] no CORS headers / reflected Origin in api, admin, includes"

# 27. Every external script/stylesheet is SRI-pinned (Google Fonts CSS is per-browser, so exempt).
while IFS= read -r tag; do
    file="${tag%%:*}"
    echo "$tag" | grep -q 'fonts.googleapis.com' && continue
    echo "$tag" | grep -qE 'integrity="sha(384|512)-[A-Za-z0-9+/=]{40,}"' && echo "$tag" | grep -q 'crossorigin="anonymous"' \
        || fail "$(rel "$file") external tag without integrity/crossorigin: $(echo "${tag#*:}" | cut -c1-140)"
done < <(grep -rnoE '<(script[^>]+src|link[^>]+href)="https://[^>]*>' "$CRAFT" --include='*.php' | grep -v -E '/(vendor|node_modules)/' | grep -vE '<link[^>]+rel="(icon|preconnect)"')
if hits="$(grep -nP "@import url\('https://(?!fonts\.googleapis\.com)" "$CRAFT"/assets/css/*.css)"; then
    fail "CSS @import of a CDN stylesheet (cannot carry SRI):"$'\n'"$hits"
fi
for lib in fontawesome-free@ jquery@; do
    n="$(grep -rhoE "${lib}[0-9.]+" "$CRAFT" --include='*.php' --include='*.css' | sort -u | wc -l)"
    [ "$n" -le 1 ] || fail "more than one ${lib%@} version is loaded across pages"
done
echo "   [27] SRI on every external script/stylesheet; one Font Awesome and one jQuery version"

# 28. CSP: no unused CDNs, no unsafe-eval, no dead RPC host patterns.
if grep -nE "unpkg\.com|ajax\.googleapis\.com|cdnjs\.cloudflare\.com|'unsafe-eval'|polygon-rpc\.com|\*\.avax\.network|infura\.io" "$CRAFT/.htaccess"; then
    fail ".htaccess CSP lists an unused CDN, unsafe-eval, or a dead RPC host pattern"
fi
grep -q "https://\*.publicnode.com" "$CRAFT/.htaccess" || fail ".htaccess CSP connect-src misses https://*.publicnode.com"
echo "   [28] CSP trimmed to the hosts in use"

# 29. Retired artifacts and the destructive legacy reseeder stay gone; .mjs is LF.
if hits="$(grep -rn "ADVANCED_ERC20\|EVM_Advanced_Basic_ERC20\|'BASIC_REFLECTION'" "$CRAFT" "$ROOT/scripts" --include='*.php' --include='*.js' --include='*.mjs' --include='*.sql' --include='*.json' | grep -v -E '/(vendor|node_modules)/')"; then
    fail "retired template id or artifact referenced:"$'\n'"$hits"
fi
ls "$CRAFT"/contracts/evm/*/EVM_Advanced_Basic_ERC20_* >/dev/null 2>&1 && fail "orphaned EVM_Advanced_Basic_ERC20 artifact files are back"
[ -e "$CRAFT/database/seed-options.php" ] && fail "database/seed-options.php is back (it wipes tables and seeds retired ids)"
grep -qxF '*.mjs text eol=lf' "$ROOT/.gitattributes" || fail ".gitattributes is missing '*.mjs text eol=lf'"
echo "   [29] no ADVANCED_ERC20 / legacy BASIC_REFLECTION / seed-options.php; *.mjs is LF"

# 30. PHP 8.3+ only: composer.json, the lock's platform and the Docker image agree.
#     The lock resolves for PHP 8.3.0 so the same vendor/ runs on SiteGround 8.3 or 8.4.
grep -qE '"php": ">=8\.3"' "$CRAFT/composer.json" || fail 'craft/composer.json must require "php": ">=8.3"'
php -r '$j = json_decode(file_get_contents($argv[1]), true); $l = json_decode(file_get_contents($argv[2]), true);
    exit(($j["config"]["platform"]["php"] ?? "") === "8.3.0" && ($l["platform-overrides"]["php"] ?? "") === "8.3.0"
        && ($l["platform"]["php"] ?? "") === ">=8.3" ? 0 : 1);' "$CRAFT/composer.json" "$CRAFT/composer.lock" \
    || fail "composer.json config.platform.php and composer.lock must both pin 8.3.0 (run composer update --lock)"
grep -qx 'FROM php:8.4-apache' "$ROOT/docker/Dockerfile" || fail "docker/Dockerfile must be FROM php:8.4-apache"
if grep -rnE "php:8\.[0-2]-|PHP 8\.[0-2]\b" "$ROOT/docker" "$ROOT/README.md" "$ROOT/docker-compose.yml" | grep -v "security support ends"; then
    fail "docs or Docker still name PHP 8.2 or older as the runtime"
fi
echo "   [30] PHP >=8.3 (composer.json + lock platform 8.3.0), Docker php:8.4-apache"

# 31. No implicitly nullable parameters (deprecated in PHP 8.4), caught on any PHP version.
if hits="$(grep -rnP 'function\s*&?\s*\w*\s*\([^)]*(?<![?|\w\\])\b(?!null\b|mixed\b)[A-Za-z_\\][\w\\]*\s+&?(\.\.\.)?\$\w+\s*=\s*null\b' "$CRAFT" "$ROOT/scripts" --include='*.php' | grep -v -E '/(vendor|node_modules)/')"; then
    fail "implicitly nullable parameter (write ?Type \$x = null):"$'\n'"$hits"
fi
echo "   [31] no implicitly nullable parameters"

# 32. Solidity: exact pragmas only, all equal to the solc version craft/package.json pins.
SOLC_PIN="$(php -r '$p = json_decode(file_get_contents($argv[1]), true); echo $p["devDependencies"]["solc"] ?? "";' "$CRAFT/package.json")"
echo "$SOLC_PIN" | grep -qxE '[0-9]+\.[0-9]+\.[0-9]+' || fail "craft/package.json must pin solc to an exact version (got '$SOLC_PIN')"
if hits="$(grep -nE '^\s*pragma solidity' "$CRAFT"/contracts/solidity/*.sol | grep -vF "pragma solidity $SOLC_PIN;")"; then
    fail "pragma differs from solc $SOLC_PIN (no ^, ~ or ranges):"$'\n'"$hits"
fi
[ "$(grep -lE '^\s*pragma solidity' "$CRAFT"/contracts/solidity/*.sol | wc -l)" -eq "$(ls "$CRAFT"/contracts/solidity/*.sol | wc -l)" ] \
    || fail "every .sol file must declare pragma solidity $SOLC_PIN;"
if [ -f "$CRAFT/node_modules/solc/package.json" ]; then
    installed="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["version"];' "$CRAFT/node_modules/solc/package.json")"
    [ "$installed" = "$SOLC_PIN" ] || fail "installed solc $installed != pinned $SOLC_PIN (cd craft && npm ci)"
fi
echo "   [32] pragma solidity $SOLC_PIN everywhere == pinned solc"

echo
# 33. Owner mint() disclosure matches the Solidity: every template whose .sol has an owner-only
#     mint() shows the Step 4 note and the PDF line; no other template does.
"${PHP_STRICT[@]}" "$ROOT/scripts/tests/owner-mint-disclosure.test.php" >/tmp/cc-mint.$$ 2>&1 || { grep -v '^PASS' /tmp/cc-mint.$$; fail "scripts/tests/owner-mint-disclosure.test.php failed"; }
grep -qE "$php_diag" /tmp/cc-mint.$$ && fail "scripts/tests/owner-mint-disclosure.test.php printed PHP diagnostics under E_ALL"
echo "   [33] $(tail -1 /tmp/cc-mint.$$) (owner mint() disclosure == .sol)"
rm -f /tmp/cc-mint.$$

# 34. Solana options are real: one spec (craft/contracts/solana-templates.json) drives the bundle
#     and the server, and the retired fake fields never come back. Per-field wiring for every
#     template is asserted by forms-and-artifacts.test.php ([23]).
SPEC="$CRAFT/contracts/solana-templates.json"
php -r 'exit(count(json_decode(file_get_contents($argv[1]), true)["templates"] ?? []) === 6 ? 0 : 1);' "$SPEC" || fail "$(rel "$SPEC") must define all 6 Solana templates"
grep -q "solana-templates.json" "$ROOT/scripts/solana/entry.mjs" || fail "scripts/solana/entry.mjs must import solana-templates.json"
grep -q "solana-templates.json" "$CRAFT/includes/solana.php" || fail "includes/solana.php must read solana-templates.json"
if hits="$(grep -lE '"(confidential_transfers|governance_tax|yield_tax)"' "$CRAFT"/contracts/json-options/Solana_*.json)"; then
    fail "retired fake Solana fields are back:"$'\n'"$hits"
fi
if hits="$(grep -n "CC_SOL_TEMPLATE_PROGRAMS" -r "$CRAFT" "$ROOT/scripts" --include='*.php' --include='*.js' --include='*.mjs' | grep -v -E '/(vendor|node_modules)/')"; then
    fail "CC_SOL_TEMPLATE_PROGRAMS was replaced by solana-templates.json:"$'\n'"$hits"
fi
[ -f "$ROOT/scripts/tests/fixtures/solana-simulated-mints.json" ] || fail "missing scripts/tests/fixtures/solana-simulated-mints.json (node scripts/tests/solana-bundle.test.mjs --devnet --mainnet --write-fixture)"
echo "   [34] Solana spec shared by bundle + server; no fake Solana fields"

echo
if [ "$errors" -gt 0 ]; then
    echo "check.sh: $errors error(s)"
    exit 1
fi
echo "check.sh: 0 errors"
