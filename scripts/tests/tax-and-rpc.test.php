<?php
/**
 * scripts/tests/tax-and-rpc.test.php
 * Unit tests for craft/includes/tax-limits.php and craft/includes/chain-rpc.php
 * (no network, no DB). Also checks the per-template tax fields against the
 * constructor require() in every craft/contracts/solidity/*.sol.
 *   php scripts/tests/tax-and-rpc.test.php
 */
require __DIR__ . '/../../craft/includes/tax-limits.php';
require __DIR__ . '/../../craft/includes/chain-rpc.php';

$pass = 0; $fail = 0;
function check(string $name, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detail !== '' ? '  -> ' . json_encode($detail) : '') . "\n"; }
}
function rejects(callable $fn): ?string {
    try { $fn(); return null; } catch (InvalidArgumentException $e) { return $e->getMessage(); }
}

// --- Tax fields match each contract's constructor total-tax require() ----------
$contractFor = [
    'BASIC_ERC20' => 'BasicERC20', 'BASIC_REFLECTION_BASIC' => 'BasicReflection',
    'ADVANCED_REFLECTION' => 'BasicReflection', 'ERC20PAUSABLE' => 'ERC20Pausable',
    'ERC_4626' => 'ERC4626Vault', 'EVERGROW_DIVIDENDS' => 'EverGrowDividends',
    'GOVERNANCE_YIELD' => 'GovernanceYield', 'OPENZEPPELIN_GOVERNOR' => 'OZGovernor',
    'SAFEMOON_ENHANCED' => 'SafeMoonEnhanced',
];
$solDir = __DIR__ . '/../../craft/contracts/solidity/';
check('every .sol contract is mapped', count(array_unique($contractFor)) === count(glob($solDir . '*.sol')));
foreach ($contractFor as $template => $contract) {
    $src = (string) @file_get_contents($solDir . $contract . '.sol');
    $ctor = preg_match('/constructor\s*\((.*?)\)\s*\{(.*?)\n    \}/s', $src, $m) ? $m[2] : '';
    $fields = [];
    $limit = null;
    if (preg_match('/require\(\s*([^;]*?)<=\s*(\d+)\s*,\s*"[^"]*tax[^"]*"/si', $ctor, $r)) {
        $limit = (int) $r[2];
        $expr = $r[1];
        if (preg_match('/^\s*(\w+)\s*$/', $expr, $one) && preg_match('/uint256\s+' . $one[1] . '\s*=\s*([^;]+);/', $ctor, $sum)) {
            $expr = $sum[1]; // BasicReflection: uint256 totalTax = a + b + ...; require(totalTax <= 2500)
        }
        preg_match_all('/_(\w+)Tax\b/', $expr, $names);
        foreach ($names[1] as $n) {
            $fields[] = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $n)) . '_tax';
        }
    }
    check("$template fields match $contract constructor", $fields === CC_TEMPLATE_TAX_FIELDS[$template], [$fields, CC_TEMPLATE_TAX_FIELDS[$template]]);
    check("$template constructor limit is 2500 bps", $limit === CC_MAX_TOTAL_TAX_BPS, $limit);
}

// --- Basis points -------------------------------------------------------------
check('bps: 1.5 => 150', cc_tax_bps('1.5', 'x') === 150);
check('bps: 10 => 1000', cc_tax_bps('10', 'x') === 1000);
check('bps: 0.05 => 5', cc_tax_bps('0.05', 'x') === 5);
check('bps: empty => 0', cc_tax_bps('', 'x') === 0 && cc_tax_bps(null, 'x') === 0);
foreach (['-1', 'abc', '1.555', '1e3', '0x10'] as $bad) {
    check("bps: '$bad' rejected", rejects(fn() => cc_tax_bps($bad, 'x')) !== null);
}

// --- Total cap ----------------------------------------------------------------
check('BASIC_REFLECTION 10+10+5 = 25% allowed', cc_check_total_tax('BASIC_REFLECTION_BASIC',
    ['reflection_tax' => '10', 'liquidity_tax' => '10', 'burn_tax' => '5', 'marketing_tax' => '']) === 2500);
$msg = rejects(fn() => cc_check_total_tax('SAFEMOON_ENHANCED',
    ['reflection_tax' => '10', 'liquidity_tax' => '10', 'burn_tax' => '5', 'marketing_tax' => '0.5']));
check('SAFEMOON 25.5% rejected', $msg !== null);
check('rejection names the sum and the 25% limit', $msg !== null && str_contains($msg, '25.5%') && str_contains($msg, 'more than 25%'), $msg);
check('ADVANCED_REFLECTION 4 x 10% = 40% rejected', rejects(fn() => cc_check_total_tax('ADVANCED_REFLECTION',
    ['reflection_tax' => '10', 'liquidity_tax' => '10', 'burn_tax' => '10', 'marketing_tax' => '10'])) !== null);
check('BASIC_ERC20 10+10 allowed', cc_check_total_tax('BASIC_ERC20', ['reflection_tax' => '10', 'marketing_tax' => '10']) === 2000);
check('BASIC_ERC20 ignores fields its constructor does not take', cc_check_total_tax('BASIC_ERC20',
    ['marketing_tax' => '5', 'burn_tax' => '99']) === 500);
check('EVERGROW 10+10+5.01 rejected', rejects(fn() => cc_check_total_tax('EVERGROW_DIVIDENDS',
    ['dividend_tax' => '10', 'buyback_tax' => '10', 'marketing_tax' => '5.01'])) !== null);
check('ERC_4626 yield 25 allowed, 26 rejected', cc_check_total_tax('ERC_4626', ['yield_tax' => '25']) === 2500
    && rejects(fn() => cc_check_total_tax('ERC_4626', ['yield_tax' => '26'])) !== null);
check('unknown/Solana template has no EVM tax sum', cc_check_total_tax('BASIC_SPL_TOKEN', ['transfer_fee' => '10']) === 0);
check('tax rules export', cc_tax_rules()['max_total_bps'] === 2500 && isset(cc_tax_rules()['fields']['GOVERNANCE_YIELD']));

// --- RPC: public URLs never carry a key --------------------------------------
$KEY = 'abcdef0123456789abcdef0123456789';
check('public: ETH placeholder -> publicnode', cc_public_rpc_url(['id' => 'ETH', 'rpc_url' => 'https://mainnet.infura.io/v3/YOUR_INFURA_KEY']) === 'https://ethereum-rpc.publicnode.com');
check('public: SEPOLIA with a real Infura key -> publicnode (no leak)', cc_public_rpc_url(['id' => 'SEPOLIA', 'rpc_url' => "https://sepolia.infura.io/v3/$KEY"]) === 'https://ethereum-sepolia-rpc.publicnode.com');
check('public: dead polygon-rpc.com -> publicnode', cc_public_rpc_url(['id' => 'POLY', 'rpc_url' => 'https://polygon-rpc.com/']) === 'https://polygon-bor-rpc.publicnode.com');
check('public: dead BNB testnet seed -> publicnode', cc_public_rpc_url(['id' => 'BNBTEST', 'rpc_url' => 'https://data-seed-prebsc-1-s1.binance.org:8545']) === 'https://bsc-testnet-rpc.publicnode.com');
check('public: working URL kept', cc_public_rpc_url(['id' => 'BASE', 'rpc_url' => 'https://mainnet.base.org']) === 'https://mainnet.base.org');
check('public: unknown placeholder chain -> empty', cc_public_rpc_url(['id' => 'X', 'rpc_url' => 'https://x.infura.io/v3/YOUR_INFURA_KEY']) === '');

// --- RPC: server side ---------------------------------------------------------
check('server: no key, legacy ETH placeholder -> publicnode (no throw)', cc_server_rpc_url(['id' => 'ETH', 'rpc_url' => 'https://mainnet.infura.io/v3/YOUR_INFURA_KEY'], null) === 'https://ethereum-rpc.publicnode.com');
check('server: no key, SEPOLIA publicnode', cc_server_rpc_url(['id' => 'SEPOLIA', 'rpc_url' => 'https://ethereum-sepolia-rpc.publicnode.com'], '') === 'https://ethereum-sepolia-rpc.publicnode.com');
check('server: key set, ETH uses Infura', cc_server_rpc_url(['id' => 'ETH', 'rpc_url' => 'https://ethereum-rpc.publicnode.com'], $KEY) === "https://mainnet.infura.io/v3/$KEY");
check('server: key set, SEPOLIA uses Infura', cc_server_rpc_url(['id' => 'SEPOLIA', 'rpc_url' => 'https://ethereum-sepolia-rpc.publicnode.com'], $KEY) === "https://sepolia.infura.io/v3/$KEY");
check('server: key set, placeholder URL filled', cc_server_rpc_url(['id' => 'BASE', 'rpc_url' => 'https://base-mainnet.infura.io/v3/YOUR_INFURA_KEY'], $KEY) === "https://base-mainnet.infura.io/v3/$KEY");
check('server: key set, POLY keeps its public RPC', cc_server_rpc_url(['id' => 'POLY', 'rpc_url' => 'https://polygon-bor-rpc.publicnode.com'], $KEY) === 'https://polygon-bor-rpc.publicnode.com');
check('server: malformed key ignored', cc_server_rpc_url(['id' => 'ETH', 'rpc_url' => 'https://ethereum-rpc.publicnode.com'], 'bad key/../') === 'https://ethereum-rpc.publicnode.com');
check('server: dead POLY URL -> publicnode', cc_server_rpc_url(['id' => 'POLY', 'rpc_url' => 'https://polygon-rpc.com/'], null) === 'https://polygon-bor-rpc.publicnode.com');
$threw = false;
try { cc_server_rpc_url(['id' => 'X', 'rpc_url' => 'https://x.infura.io/v3/YOUR_INFURA_KEY'], null); } catch (RuntimeException $e) { $threw = true; }
check('server: no key and no public fallback -> clear error', $threw);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
