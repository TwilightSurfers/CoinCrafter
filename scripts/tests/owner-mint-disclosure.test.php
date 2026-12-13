<?php
/**
 * scripts/tests/owner-mint-disclosure.test.php
 * The owner mint() disclosure can never drift from the contracts: parses every
 * craft/contracts/solidity/*.sol, maps it to its templates (compile.js prefixes +
 * api/get-contract-artifacts.php), and checks includes/owner-powers.php, the Step 4
 * form notes and the PDF lines against what the Solidity actually exposes.
 *   php scripts/tests/owner-mint-disclosure.test.php
 */
$root = dirname(__DIR__, 2) . '/craft/';
require $root . 'includes/owner-powers.php';

$pass = 0; $fail = 0;
function check(string $name, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detail !== '' ? '  -> ' . json_encode($detail) : '') . "\n"; }
}

/** True when the Solidity source has an owner-only "function mint(". */
function sol_owner_mint(string $src): bool {
    $src = preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $src); // ignore comments
    return (bool) preg_match('/function\s+mint\s*\([^)]*\)[^{;]*\bonlyOwner\b/', $src);
}
function sol_owner_burn_from(string $src): bool {
    $src = preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $src);
    return (bool) preg_match('/function\s+burn\s*\(\s*address\s+\w+\s*,[^)]*\)[^{;]*\bonlyOwner\b/', $src);
}
check('parser: owner mint detected', sol_owner_mint("function mint(address to, uint256 a) external onlyOwner {"));
check('parser: commented-out or public mint ignored', !sol_owner_mint("// function mint(address to) external onlyOwner {}\nfunction mint(uint256 a) external {")
    && !sol_owner_mint('/* function mint(address to) external onlyOwner {} */'));

// prefix -> .sol from compile.js; template -> prefix from get-contract-artifacts.php
$compile = (string) file_get_contents($root . 'contracts/compile.js');
preg_match_all("/sol:\s*'([A-Za-z0-9]+\.sol)',\s*contractName:\s*'\w+',\s*prefix:\s*'(EVM_\w+)'/", $compile, $cm, PREG_SET_ORDER);
$solByPrefix = [];
foreach ($cm as $row) { $solByPrefix[$row[2]] = $row[1]; }
$api = (string) file_get_contents($root . 'api/get-contract-artifacts.php');
preg_match_all("/'([A-Z0-9_]+)'\s*=>\s*'(EVM_[A-Za-z0-9_]+)'/", $api, $am, PREG_SET_ORDER);
check('9 EVM templates map to compiled sources', count($am) === 9 && count($solByPrefix) === 9, [count($am), count($solByPrefix)]);

$mintable = []; $fixed = [];
foreach ($am as [, $template, $prefix]) {
    $sol = $solByPrefix[$prefix] ?? null;
    $src = $sol ? (string) file_get_contents($root . "contracts/solidity/$sol") : '';
    check("$template -> $sol exists", $src !== '');
    if (sol_owner_mint($src)) { $mintable[$template] = $sol; } else { $fixed[] = $template; }
    check("$template: owner burn(from) is disclosed together with mint()", !sol_owner_mint($src) || sol_owner_burn_from($src));
}
ksort($mintable);
$declared = CC_EVM_OWNER_MINT_TEMPLATES;
ksort($declared);
check('CC_EVM_OWNER_MINT_TEMPLATES == templates whose .sol has an owner mint()', $declared === $mintable, ['declared' => $declared, 'contracts' => $mintable]);
echo 'INFO owner mint(): ' . implode(', ', array_keys($mintable)) . '; fixed supply: ' . ($fixed ? implode(', ', $fixed) : 'none') . "\n";

// Step 4 form notes: present on every mintable EVM template, absent on every other.
$page = (string) file_get_contents($root . 'coins/create-crypto-token.php');
preg_match_all("/'([A-Z0-9_]+)' => '(EVM_[A-Za-z0-9_]+)\.json'/", $page, $jm, PREG_SET_ORDER);
foreach ($jm as [, $template, $formFile]) {
    $form = json_decode((string) file_get_contents($root . "contracts/json-options/$formFile.json"), true);
    $notes = array_values(array_filter($form['form_options'] ?? [], fn($f) => ($f['id'] ?? '') === 'owner_mint_note'));
    $isNote = count($notes) === 1 && ($notes[0]['type'] ?? '') === 'note' && str_contains($notes[0]['description'] ?? '', 'mint()');
    check("$template form: owner mint() note " . (isset($mintable[$template]) ? 'shown' : 'absent'), isset($mintable[$template]) ? $isNote : $notes === []);
}

// PDF lines (api/generate-pdf.php prints cc_owner_power_lines()).
foreach (array_column($am, 1) as $template) {
    $has = in_array(CC_OWNER_MINT_LINE, cc_owner_power_lines('EVM', $template, []), true);
    check("$template PDF: mint disclosure " . (isset($mintable[$template]) ? 'shown' : 'absent'), $has === isset($mintable[$template]));
}
check('PDF: a fixed-supply EVM template gets no mint line', cc_owner_power_lines('EVM', 'NOT_MINTABLE', []) === []);
check('PDF: Solana with mint authority kept -> mint line', str_starts_with(cc_owner_power_lines('SOLANA', 'BASIC_SPL_TOKEN', [])[0] ?? '', CC_OWNER_MINT_LINE));
check('PDF: Solana fixed supply (revoked) -> no mint line', cc_owner_power_lines('SOLANA', 'ADVANCED_SPL_TOKEN', ['revoke_mint_authority' => '1']) === []);
check('PDF: Solana freeze / delegate / pause powers disclosed', count(cc_owner_power_lines('SOLANA', 'PREMIUM_TOKEN_2022',
    ['revoke_mint_authority' => '1', 'freeze_authority' => '1', 'permanent_delegate' => '1', 'pausable' => '1'])) === 3);
$pdf = (string) file_get_contents($root . 'api/generate-pdf.php');
check('generate-pdf.php loads owner-powers.php and renders the section', str_contains($pdf, "includes/owner-powers.php")
    && str_contains($pdf, 'generateOwnerPowersSection($deployment)') && str_contains($pdf, 'cc_owner_power_lines('));
check('generate-pdf.php no longer claims a fixed supply for Basic ERC20', !str_contains($pdf, 'Fixed total supply'));

echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
