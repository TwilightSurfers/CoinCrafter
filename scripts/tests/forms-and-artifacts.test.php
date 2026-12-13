<?php
/**
 * scripts/tests/forms-and-artifacts.test.php
 * Static checks (no network, no DB) that every EVM form field feeds a constructor
 * input, every constructor input has a mapping in deployment-manager.js, and every
 * compiled artifact is reachable from api/get-contract-artifacts.php; every Solana
 * form field is an option craft/contracts/solana-templates.json wires on-chain; and
 * the seed + Phase 4 migration unlock mainnet Premium EVM and all Solana templates.
 *   php scripts/tests/forms-and-artifacts.test.php
 */
$root = dirname(__DIR__, 2) . '/craft/';
$pass = 0; $fail = 0;
function check(string $name, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detail !== '' ? '  -> ' . json_encode($detail) : '') . "\n"; }
}
function snake(string $key): string {
    $special = ['name' => 'token_name', 'symbol' => 'token_symbol', 'initialSupply' => 'initial_supply', 'totalSupply' => 'initial_supply'];
    return $special[$key] ?? strtolower(preg_replace('/([A-Z])/', '_$1', $key));
}

// Constructor keys deployment-manager.js knows how to fill.
$dm = file_get_contents($root . 'assets/js/deployment-manager.js');
preg_match('/prepareConstructorArgs\(formData, constructorInfo\) \{(.*?)\n    \}\n/s', $dm, $m);
preg_match_all("/case '(\w+)':/", $m[1] ?? '', $cases);
$dmKeys = $cases[1];
check('prepareConstructorArgs has cases', count($dmKeys) >= 15, $dmKeys);

// Artifact map in get-contract-artifacts.php.
$api = file_get_contents($root . 'api/get-contract-artifacts.php');
preg_match_all("/'([A-Z0-9_]+)'\s*=>\s*'(EVM_[A-Za-z0-9_]+)'/", $api, $am, PREG_SET_ORDER);
$artifactMap = [];
foreach ($am as $row) { $artifactMap[$row[1]] = $row[2]; }

// Template -> form JSON map in the page.
$page = file_get_contents($root . 'coins/create-crypto-token.php');
preg_match_all("/'([A-Z0-9_]+)' => '(EVM_[A-Za-z0-9_]+)\.json'/", $page, $jm, PREG_SET_ORDER);
check('page maps 9 EVM templates to forms', count($jm) === 9, count($jm));

$usedPrefixes = [];
foreach ($jm as [, $template, $formFile]) {
    $form = json_decode((string) file_get_contents($root . "contracts/json-options/$formFile.json"), true);
    check("$template form JSON parses", is_array($form));
    $prefix = $artifactMap[$template] ?? null;
    check("$template has an artifact mapping", $prefix !== null);
    if (!$prefix || !is_array($form)) continue;
    $usedPrefixes[] = $prefix;
    $abi = json_decode((string) file_get_contents($root . "contracts/evm/abi/{$prefix}_Abi.json"), true);
    $ctor = array_values(array_filter($abi ?: [], fn($x) => ($x['type'] ?? '') === 'constructor'))[0] ?? ['inputs' => []];
    $keys = array_map(fn($i) => ltrim($i['name'], '_'), $ctor['inputs']);
    $unmapped = array_values(array_diff($keys, $dmKeys));
    check("$template: every constructor input is mapped in prepareConstructorArgs", $unmapped === [], $unmapped);
    $consumed = array_map('snake', $keys);
    $dead = [];
    foreach ($form['form_options'] as $field) {
        if (($field['type'] ?? '') === 'note' || $field['id'] === 'initial_supply_options') continue;
        if (!in_array($field['id'], $consumed, true)) $dead[] = $field['id'];
    }
    check("$template: no dead form fields", $dead === [], $dead);
}

// Every committed ABI/bytecode pair is used by a template, and every pair is complete.
foreach (glob($root . 'contracts/evm/abi/*_Abi.json') as $abiFile) {
    $prefix = basename($abiFile, '_Abi.json');
    check("$prefix artifact is used by a template", in_array($prefix, $usedPrefixes, true));
    check("$prefix has bytecode", is_file($root . "contracts/evm/bytecode/{$prefix}_Bytecode.bin"));
}
check('no artifact mapping without a template form', array_diff(array_keys($artifactMap), array_column($jm, 1)) === [],
    array_values(array_diff(array_keys($artifactMap), array_column($jm, 1))));

// Premium EVM templates are ACTIVE on all 5 EVM testnets (seed and Phase 2 migration share the block).
$premium = ['ERC_4626', 'EVERGROW_DIVIDENDS', 'GOVERNANCE_YIELD', 'OPENZEPPELIN_GOVERNOR', 'SAFEMOON_ENHANCED', 'ERC20PAUSABLE'];
foreach (['database/seed-data.sql', 'database/migrations/2026-12-12-phase2-premium-testnets-and-cleanup.sql'] as $f) {
    $sql = (string) file_get_contents($root . $f);
    $a = strpos($sql, '-- --- Premium EVM templates: ACTIVE and free on every EVM testnet');
    $block = $a === false ? '' : substr($sql, $a, strpos($sql, "status = 'ACTIVE';", $a) - $a);
    $missing = array_values(array_filter($premium, fn($t) => strpos($block, "'$t'") === false));
    check("$f unlocks all 6 Premium templates", $block !== '' && $missing === [], $missing);
    $nets = array_values(array_filter(['SEPOLIA', 'BASESEP', 'BNBTEST', 'FUJI', 'AMOY'], fn($c) => strpos($block, "'$c'") === false));
    check("$f covers all 5 EVM testnets", $block !== '' && $nets === [], $nets);
    check("$f leaves mainnet Premium out of the ACTIVE block", $block !== '' && !preg_match("/'(ETH|BNB|POLY|AVAX|BASE)'/", $block));
}

// Mainnet Premium EVM (Phase 4): seed and migration carry the same ACTIVE block, 6 x 5 rows.
$sqlBlock = function (string $sql, string $marker): string {
    $a = strpos($sql, $marker);
    return $a === false ? '' : substr($sql, $a, strpos($sql, "status = 'ACTIVE';", $a) + strlen("status = 'ACTIVE'") - $a);
};
$seed = (string) file_get_contents($root . 'database/seed-data.sql');
$mig4 = (string) file_get_contents($root . 'database/migrations/2026-12-12-phase4-mainnet-premium-and-solana.sql');
$mainnetMarker = '-- --- Premium EVM templates: ACTIVE on every EVM mainnet';
$pm = $sqlBlock($seed, $mainnetMarker);
check('seed and Phase 4 migration share the mainnet Premium block', $pm !== '' && $pm === $sqlBlock($mig4, $mainnetMarker));
$missing = array_values(array_filter($premium, fn($t) => !str_contains($pm, "'$t'")));
check('mainnet Premium block: all 6 Premium templates', $pm !== '' && $missing === [], $missing);
$missing = array_values(array_filter(['ETH', 'BASE', 'BNB', 'POLY', 'AVAX'], fn($c) => !str_contains($pm, "'$c'")));
check('mainnet Premium block: ETH, BASE, BNB, POLY, AVAX', $pm !== '' && $missing === [], $missing);
check('mainnet Premium block: PREMIUM tier, mainnets only, ACTIVE', str_contains($pm, "'PREMIUM' AS tier_id") && str_contains($pm, 'c.is_testnet = 0')
    && str_contains($pm, "'ACTIVE' AS status") && !preg_match("/'(SEPOLIA|BASESEP|BNBTEST|FUJI|AMOY)'/", $pm));
check('mainnet Premium block upserts ACTIVE', str_ends_with(trim($pm), "status = 'ACTIVE'"));
check('no mainnet Premium row left COMING_SOON in the seed', !preg_match("/^\('(ETH|BNB|POLY|AVAX|BASE)', 'PREMIUM', .*'COMING_SOON'/m", $seed));
$solMarker = '-- --- Solana templates: all 6 ACTIVE on Solana Devnet (free) and mainnet';
$sb = $sqlBlock($seed, $solMarker);
check('seed and Phase 4 migration share the Solana block', $sb !== '' && $sb === $sqlBlock($mig4, $solMarker));

// Solana forms <-> craft/contracts/solana-templates.json <-> bundle + server.
$spec = json_decode((string) file_get_contents($root . 'contracts/solana-templates.json'), true);
$entry = (string) file_get_contents(dirname($root) . '/scripts/solana/entry.mjs');
$solPhp = (string) file_get_contents($root . 'includes/solana.php');
$tiers = ['BASIC' => 'BASIC', 'ADVANCED' => 'ADVANCED', 'PREMIUM' => 'PREMIUM'];
preg_match_all("/'([A-Z0-9_]+)' => '(Solana_[A-Za-z0-9_]+)\.json'/", $page, $sm, PREG_SET_ORDER);
check('page maps all 6 Solana templates to forms', count($sm) === 6 && array_diff(array_keys($spec['templates']), array_column($sm, 1)) === []);
foreach ($sm as [, $template, $formFile]) {
    $form = json_decode((string) file_get_contents($root . "contracts/json-options/$formFile.json"), true);
    $t = $spec['templates'][$template] ?? null;
    check("$template is in solana-templates.json", is_array($t));
    if (!is_array($t) || !is_array($form)) continue;
    $allowed = array_merge($spec['common_fields'], $t['features']);
    $ids = [];
    foreach ($form['form_options'] as $field) {
        if (($field['type'] ?? '') === 'note') continue;
        $ids[] = $field['id'];
    }
    $dead = array_values(array_diff($ids, $allowed));
    check("$template: no dead Solana form fields", $dead === [], $dead);
    $hidden = array_values(array_diff($allowed, $ids));
    check("$template: every wired option has a form field", $hidden === [], $hidden);
    $mintNote = in_array('owner_mint_note', array_column($form['form_options'], 'id'), true);
    check("$template: owner mint note present", $mintNote);
    foreach ($t['features'] as $feature) {
        // Allocations (<key>_wallet / <key>_percent) are read by one loop over the keys.
        $handled = preg_match('/^(treasury|staking)_(wallet|percent)$/', $feature, $al)
            ? in_array($al[1] . '_wallet', $t['features'], true) && str_contains($entry, "'{$al[1]}'") && str_contains($solPhp, "'{$al[1]}'")
              && str_contains($entry, "key + '_{$al[2]}'") && str_contains($solPhp, "\$key . '_{$al[2]}'")
            : str_contains($entry, $feature) && str_contains($solPhp, $feature);
        check("$template/$feature handled by entry.mjs and solana.php", $handled);
    }
}

echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
