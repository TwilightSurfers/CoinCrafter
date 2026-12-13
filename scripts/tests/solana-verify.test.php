<?php
/**
 * scripts/tests/solana-verify.test.php
 * Unit tests for craft/includes/solana.php with a mock JSON-RPC (no network, no DB).
 *   php scripts/tests/solana-verify.test.php
 */
require __DIR__ . '/../../craft/includes/solana.php';

$pass = 0; $fail = 0;
function check(string $name, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detail !== '' ? '  -> ' . json_encode($detail) : '') . "\n"; }
}

// Real-looking base58 values (mixed case matters).
$USER = '7xKXtg2CW87d97TXJSDpbD5jBkheTqA83TZRuJosgAsU';
$FEEW = '9WzDXwBbmkg8ZTbNMqUxvQRAyrZzDsGYdLVL9zYtAWWM';
$MINT = 'Gh9ZwEmdLJ8DscKNTkTqPbNwLNNBjuSzaG9Vp2KGtKJr';
$OTHER = 'HN7cABqLq46Es1jh92dQQisAq662SmxELLLsHHe4YWrH';
$SIG = '5VERv8NMvzbJMEkV8xnrLkEaWRtSz9CosKDYjCJjBRnbJLgp8uirBgmQpjKhoR4tjF3ZpRzrFmBV6UjKdiSZkQUW';
$SIG2 = '4sGjMW1sUnHzSxGspuhpqLDx6wiyjNtZAMdL4VZHirAn9RVZNXD8bfBn6SuA4yyLmpKDJBcDNBwKmGXVp7fsxhvB';

/** Mock RPC: $map[method][firstParam] => result (missing => null). Records calls. */
function rpc(array $map, ?array &$calls = null): callable {
    return function (string $method, array $params) use ($map, &$calls) {
        $calls[] = [$method, $params];
        return $map[$method][$params[0]] ?? null;
    };
}
function feeTx(string $payer, string $to, int $paid, $err = null, int $blockTime = 2000000000): array {
    return [
        'slot' => 123, 'blockTime' => $blockTime,
        'meta' => ['err' => $err, 'fee' => 5000, 'preBalances' => [5_000_000_000, 10, 1], 'postBalances' => [5_000_000_000 - $paid - 5000, 10 + $paid, 1]],
        'transaction' => ['message' => ['accountKeys' => [
            ['pubkey' => $payer, 'signer' => true, 'writable' => true],
            ['pubkey' => $to, 'signer' => false, 'writable' => true],
            ['pubkey' => '11111111111111111111111111111111', 'signer' => false, 'writable' => false],
        ], 'instructions' => []]],
    ];
}

// ---- base58 / u64 -----------------------------------------------------------
check('signature: 88-char base58 accepted', cc_sol_is_signature($SIG));
check('signature: 0x EVM hash rejected', !cc_sol_is_signature('0x' . str_repeat('ab', 32)));
check('signature: base58 excludes 0 O I l', !cc_sol_is_signature(str_repeat('0', 88)) && !cc_sol_is_signature(str_repeat('l', 88)));
check('case preserved: lowercased signature is a different value', strtolower($SIG) !== $SIG && cc_sol_is_signature($SIG));
check('u64: 1e15 x 10^4 fits', cc_sol_supply_fits_u64('1000000000000000', 4));
check('u64: 1e15 x 10^5 overflows', !cc_sol_supply_fits_u64('1000000000000000', 5));
check('u64: 18446744073 x 10^9 fits (edge)', cc_sol_supply_fits_u64('18446744073', 9));
check('u64: 18446744074 x 10^9 overflows', !cc_sol_supply_fits_u64('18446744074', 9));
check('u64: 18446744073709551615 x 10^0 fits, +1 overflows', cc_sol_supply_fits_u64('18446744073709551615', 0) && !cc_sol_supply_fits_u64('18446744073709551616', 0));
check('u64: decimals 10 and non-integers rejected', !cc_sol_supply_fits_u64('1', 10) && !cc_sol_supply_fits_u64('1.5', 2) && !cc_sol_supply_fits_u64('0', 2));
check('base units: 1000000 x 10^6', cc_sol_base_units('1000000', 6) === '1000000000000');
check('explorer: SOLDEV links carry ?cluster=devnet', cc_explorer_link('https://explorer.solana.com', 'SOLDEV', 'tx', $SIG) === "https://explorer.solana.com/tx/$SIG?cluster=devnet");
check('explorer: SOL and EVM links unchanged', cc_explorer_link('https://solscan.io', 'SOL', 'address', $MINT) === "https://solscan.io/address/$MINT"
    && cc_explorer_link('https://basescan.org/', 'BASE', 'address', '0xabc') === 'https://basescan.org/address/0xabc');
check('SOLDEV and SOL mainnet enabled, unknown chains not', cc_sol_chain_enabled('SOLDEV') && cc_sol_chain_enabled('SOL') && !cc_sol_chain_enabled('SOLTEST'));
$ALL = ['BASIC_SPL_TOKEN', 'BASIC_TOKEN_2022', 'ADVANCED_SPL_TOKEN', 'ADVANCED_TOKEN_2022', 'PREMIUM_SPL_TOKEN', 'PREMIUM_TOKEN_2022'];
check('all 6 Solana templates enabled, unknown refused', count(array_filter($ALL, 'cc_sol_template_enabled')) === 6 && !cc_sol_template_enabled('FAKE_TOKEN'));
check('template programs: *_SPL_TOKEN -> Tokenkeg, *_TOKEN_2022 -> Token-2022', array_map('cc_sol_template_program', $ALL)
    === [CC_SOL_TOKEN_PROGRAM, CC_SOL_TOKEN_2022_PROGRAM, CC_SOL_TOKEN_PROGRAM, CC_SOL_TOKEN_2022_PROGRAM, CC_SOL_TOKEN_PROGRAM, CC_SOL_TOKEN_2022_PROGRAM]);
check('explorer: SOL mainnet on explorer.solana.com has no ?cluster', cc_explorer_link('https://explorer.solana.com', 'SOL', 'address', $MINT) === "https://explorer.solana.com/address/$MINT"
    && cc_explorer_link('https://explorer.solana.com', 'SOL', 'tx', $SIG) === "https://explorer.solana.com/tx/$SIG");
check('quote: $9.99 at $200/SOL = 49,950,000 lamports', cc_sol_quote_lamports(9.99, 200.0) === '49950000');
check('tolerance: 99% of quote', cc_sol_min_accepted_lamports('49950000') === 49450500);

// ---- fee verification ------------------------------------------------------
$Q = '49950000';
$calls = [];
$ok = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 49950000)]], $calls), $SIG, $USER, $FEEW, $Q);
check('fee: valid transfer -> ok', $ok === 'ok', $ok);
check('fee: getTransaction uses jsonParsed + confirmed + maxSupportedTransactionVersion 0',
    $calls[0][0] === 'getTransaction' && $calls[0][1][1] === ['encoding' => 'jsonParsed', 'commitment' => 'confirmed', 'maxSupportedTransactionVersion' => 0]);
check('fee: signature passed to RPC with case preserved', $calls[0][1][0] === $SIG);
check('fee: within 1% tolerance -> ok', cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 49450500)]]), $SIG, $USER, $FEEW, $Q) === 'ok');
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 49450499)]]), $SIG, $USER, $FEEW, $Q);
check('fee: underpaid -> rejected', $r === 'payment amount is below the quoted fee', $r);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $OTHER, 49950000)]]), $SIG, $USER, $FEEW, $Q);
check('fee: wrong recipient -> rejected', $r === 'payment was not sent to the platform fee wallet', $r);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 49950000, ['InstructionError' => [0, 'Custom']])]]), $SIG, $USER, $FEEW, $Q);
check('fee: failed tx (meta.err) -> rejected', $r === 'transaction failed on-chain', $r);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($OTHER, $FEEW, 49950000)]]), $SIG, $USER, $FEEW, $Q);
check('fee: paid by another wallet -> rejected', $r === 'payment was not sent from the deploying wallet', $r);
$r = cc_sol_verify_fee(rpc([]), $SIG, $USER, $FEEW, $Q);
check('fee: not found yet -> pending', $r === 'pending', $r);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 49950000, null, 1000)]]), $SIG, $USER, $FEEW, $Q, 2000);
check('fee: paid before the deployment existed -> rejected', $r === 'payment was made before this deployment was created', $r);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [strtolower($SIG) => feeTx($USER, $FEEW, 49950000)]]), $SIG, $USER, $FEEW, $Q);
check('fee: lowercased signature does not match the real tx', $r === 'pending', $r);
check('replay: hash used by another deployment -> rejected', cc_fee_tx_reuse_reason(null, $SIG, true) === 'This fee transaction was already used for another deployment');
check('replay: different hash already recorded -> rejected', cc_fee_tx_reuse_reason($SIG2, $SIG, false) === 'A different fee payment is already recorded for this deployment');
check('replay: same hash re-submitted (retry) -> allowed', cc_fee_tx_reuse_reason($SIG, $SIG, false) === null && cc_fee_tx_reuse_reason(null, $SIG, false) === null);

// ---- mint verification -----------------------------------------------------
function mintTx(string $payer, string $mint, string $program, $err = null, bool $mintSigner = true): array {
    return [
        'slot' => 4242, 'blockTime' => 2000000000,
        'meta' => ['err' => $err, 'fee' => 10000, 'preBalances' => [], 'postBalances' => []],
        'transaction' => ['message' => [
            'accountKeys' => [
                ['pubkey' => $payer, 'signer' => true, 'writable' => true],
                ['pubkey' => $mint, 'signer' => $mintSigner, 'writable' => true],
            ],
            'instructions' => [
                ['program' => 'system', 'programId' => '11111111111111111111111111111111', 'parsed' => ['type' => 'createAccount', 'info' => ['newAccount' => $mint]]],
                ['program' => $program === CC_SOL_TOKEN_PROGRAM ? 'spl-token' : 'spl-token-2022', 'programId' => $program,
                 'parsed' => ['type' => 'initializeMint2', 'info' => ['mint' => $mint, 'decimals' => 6]]],
            ],
        ]],
    ];
}
function mintAccount(string $owner, array $info): array {
    return ['context' => ['slot' => 4243], 'value' => ['owner' => $owner, 'lamports' => 1, 'executable' => false,
        'data' => ['program' => 'spl-token', 'space' => 82, 'parsed' => ['type' => 'mint', 'info' => $info]]]];
}
$splInfo = ['decimals' => 6, 'supply' => '1000000000000', 'mintAuthority' => $USER, 'freezeAuthority' => null, 'isInitialized' => true];
$expectSpl = cc_sol_token_config('BASIC_SPL_TOKEN', [], '1000000', 6) + ['user_wallet' => $USER, 'name' => 'Sol Coin', 'symbol' => 'SLC'];
$good = ['getTransaction' => [$SIG => mintTx($USER, $MINT, CC_SOL_TOKEN_PROGRAM)], 'getAccountInfo' => [$MINT => mintAccount(CC_SOL_TOKEN_PROGRAM, $splInfo)]];
$r = cc_sol_verify_mint(rpc($good), $SIG, $MINT, $expectSpl);
check('mint SPL: valid -> ok with slot + fee from chain', $r === ['ok' => true, 'slot' => 4242, 'fee' => 10000], $r);
$bad = $good; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_2022_PROGRAM, $splInfo);
check('mint SPL: owned by Token-2022 instead of Tokenkeg -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'transaction did not initialize this mint with the expected token program'
    || cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint is owned by the wrong token program');
$bad = $good; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_PROGRAM, ['decimals' => 9] + $splInfo);
check('mint SPL: wrong decimals -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint decimals do not match');
$bad = $good; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_PROGRAM, ['supply' => '999'] + $splInfo);
check('mint SPL: wrong supply -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint supply does not match');
$bad = $good; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_PROGRAM, ['mintAuthority' => $OTHER] + $splInfo);
check('mint SPL: someone else holds mint authority -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint authority is not the deploying wallet');
$bad = $good; $bad['getTransaction'][$SIG] = mintTx($OTHER, $MINT, CC_SOL_TOKEN_PROGRAM);
check('mint SPL: paid by another wallet -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint transaction was not paid by the deploying wallet');
$bad = $good; $bad['getTransaction'][$SIG] = mintTx($USER, $MINT, CC_SOL_TOKEN_PROGRAM, ['InstructionError' => [1, 'Custom']]);
check('mint SPL: failed tx -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint transaction failed on-chain');
$bad = $good; $bad['getTransaction'][$SIG] = mintTx($USER, $MINT, CC_SOL_TOKEN_PROGRAM, null, false);
check('mint SPL: tx did not create this mint -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expectSpl)['reason'] === 'mint account was not created by this transaction');
check('mint SPL: unconfirmed -> pending', cc_sol_verify_mint(rpc([]), $SIG, $MINT, $expectSpl)['reason'] === 'pending');
check('mint: unknown template refused', cc_sol_verify_mint(rpc($good), $SIG, $MINT, ['template' => 'FAKE_TOKEN'] + $expectSpl)['reason'] === 'template is not available on Solana');
check('mint: config program must match the template', cc_sol_verify_mint(rpc($good), $SIG, $MINT, ['program' => CC_SOL_TOKEN_2022_PROGRAM] + $expectSpl)['reason'] === 'template is not available on Solana');

$info22 = ['decimals' => 9, 'supply' => '1000000000000000000', 'mintAuthority' => $USER, 'freezeAuthority' => null, 'isInitialized' => true,
    'extensions' => [
        ['extension' => 'transferFeeConfig', 'state' => ['transferFeeConfigAuthority' => $USER, 'withdrawWithheldAuthority' => $USER, 'withheldAmount' => 0,
            'olderTransferFee' => ['epoch' => 800, 'maximumFee' => 1000000000000000000, 'transferFeeBasisPoints' => 250],
            'newerTransferFee' => ['epoch' => 800, 'maximumFee' => 1000000000000000000, 'transferFeeBasisPoints' => 250]]],
        ['extension' => 'metadataPointer', 'state' => ['authority' => $USER, 'metadataAddress' => $MINT]],
        ['extension' => 'tokenMetadata', 'state' => ['updateAuthority' => $USER, 'mint' => $MINT, 'name' => 'Surf Token 2022', 'symbol' => 'SURF', 'uri' => '', 'additionalMetadata' => []]],
    ]];
$expect22 = cc_sol_token_config('BASIC_TOKEN_2022', ['transfer_fee' => '2.5'], '1000000000', 9) + ['user_wallet' => $USER, 'name' => 'Surf Token 2022', 'symbol' => 'SURF'];
$good22 = ['getTransaction' => [$SIG => mintTx($USER, $MINT, CC_SOL_TOKEN_2022_PROGRAM)], 'getAccountInfo' => [$MINT => mintAccount(CC_SOL_TOKEN_2022_PROGRAM, $info22)]];
$r = cc_sol_verify_mint(rpc($good22), $SIG, $MINT, $expect22);
check('mint 2022: transfer fee + metadata pointer + on-chain name/symbol -> ok', $r['ok'] === true, $r);
check('mint 2022: wrong transfer fee bps -> rejected', cc_sol_verify_mint(rpc($good22), $SIG, $MINT, ['transfer_fee_bps' => 300] + $expect22)['reason'] === 'transfer fee does not match');
check('mint 2022: wrong on-chain name -> rejected', cc_sol_verify_mint(rpc($good22), $SIG, $MINT, ['name' => 'Other'] + $expect22)['reason'] === 'on-chain token metadata does not match');
$bad = $good22; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_2022_PROGRAM, ['extensions' => array_slice($info22['extensions'], 0, 2)] + $info22);
check('mint 2022: missing TokenMetadata -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expect22)['reason'] === 'mint extensions do not match');
$bad = $good22; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_PROGRAM, $info22);
check('mint 2022: classic SPL mint passed off as Token-2022 -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expect22)['reason'] === 'mint is owned by the wrong token program');
$bad = $good22; $bad['getTransaction'][$SIG] = mintTx($USER, $MINT, CC_SOL_TOKEN_PROGRAM);
check('mint 2022: initialized by Tokenkeg -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expect22)['reason'] === 'transaction did not initialize this mint with the expected token program');

// ---- option validation (cc_sol_token_config) -------------------------------
$throws = function (callable $fn, string $re): bool {
    try { $fn(); return false; } catch (InvalidArgumentException $e) { return (bool) preg_match($re, $e->getMessage()); }
};
check('config: Basic Token-2022 requires a transfer fee', $throws(fn() => cc_sol_token_config('BASIC_TOKEN_2022', [], '1000', 6), '/Transfer fee/'));
check('config: Advanced Token-2022 "0" = no transfer fee', cc_sol_token_config('ADVANCED_TOKEN_2022', ['transfer_fee' => '0'], '1000', 6)['transfer_fee_bps'] === null);
check('config: transfer fee 10.5% rejected', $throws(fn() => cc_sol_token_config('ADVANCED_TOKEN_2022', ['transfer_fee' => '10.5'], '1000', 6), '/0.5-10%/'));
check('config: classic SPL ignores Token-2022-only options', ($c = cc_sol_token_config('PREMIUM_SPL_TOKEN', ['transfer_fee' => '5', 'pausable' => 'on', 'interest_rate' => '3', 'governance_tax' => '2'], '1000', 6))['transfer_fee_bps'] === null
    && !$c['pausable'] && $c['interest_rate_bps'] === null && $c['fields'] === []);
check('config: allocation needs its wallet', $throws(fn() => cc_sol_token_config('PREMIUM_SPL_TOKEN', ['staking_percent' => '5'], '1000', 6), '/staking wallet/'));
check('config: allocation above 20% rejected', $throws(fn() => cc_sol_token_config('PREMIUM_SPL_TOKEN', ['treasury_wallet' => $OTHER, 'treasury_percent' => '20.5'], '1000', 6), '/0-20%/'));
check('config: EVM address as allocation wallet rejected', $throws(fn() => cc_sol_token_config('PREMIUM_SPL_TOKEN', ['treasury_wallet' => '0x' . str_repeat('a', 40), 'treasury_percent' => '5'], '1000', 6), '/Invalid treasury wallet/'));
check('config: metadata URI must be https and <= 120 chars', $throws(fn() => cc_sol_token_config('ADVANCED_TOKEN_2022', ['metadata_uri' => 'http://x.io/a'], '1000', 6), '/Metadata URI/')
    && $throws(fn() => cc_sol_token_config('ADVANCED_TOKEN_2022', ['metadata_uri' => 'https://' . str_repeat('a', 113)], '1000', 6), '/Metadata URI/')
    && cc_sol_token_config('ADVANCED_TOKEN_2022', ['metadata_uri' => 'https://arweave.net/a?b=1&c=2'], '1000', 6)['metadata_uri'] === 'https://arweave.net/a?b=1&c=2');
check('config: staking allocation is not offered on Premium Token-2022', cc_sol_token_config('PREMIUM_TOKEN_2022', ['staking_wallet' => $OTHER, 'staking_percent' => '5'], '1000', 6)['allocations'] === []);
check('config: max transfer fee overflowing u64 rejected', $throws(fn() => cc_sol_token_config('ADVANCED_TOKEN_2022', ['transfer_fee' => '1', 'transfer_fee_max' => '999999999999999'], '1000', 9), '/Maximum transfer fee/'));
check('config: stored fields rebuild the same config', ($c1 = cc_sol_token_config('PREMIUM_TOKEN_2022', ['transfer_fee' => '1.5', 'treasury_wallet' => $OTHER, 'treasury_percent' => '10', 'pausable' => 'on', 'interest_rate' => '4.5'], '5000', 6))
    === cc_sol_token_config('PREMIUM_TOKEN_2022', $c1['fields'], '5000', 6));
check('share: floor(base x bps / 10000), also beyond PHP_INT_MAX', cc_sol_share('1000000', 2000) === '200000' && cc_sol_share('18446744073709551615', 2000) === '3689348814741910323');
check('dec add: u64 sums stay exact', cc_sol_dec_add('18446744073709551615', '1') === '18446744073709551616');

// ---- mainnet fee verification (SOL) ----------------------------------------
$Qm = cc_sol_quote_lamports(49.99, 57.62);
check('quote: Premium $49.99 at $57.62/SOL = 867,580,701 lamports', $Qm === '867580701', $Qm);
check('mainnet fee: 99% floor = 858,904,893 lamports', cc_sol_min_accepted_lamports($Qm) === 858904893);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 867580701)]]), $SIG, $USER, $FEEW, $Qm);
check('mainnet fee: exact Premium payment to the configured fee wallet -> ok', $r === 'ok', $r);
$r = cc_sol_verify_fee(rpc(['getTransaction' => [$SIG => feeTx($USER, $FEEW, 858904892)]]), $SIG, $USER, $FEEW, $Qm);
check('mainnet fee: 1 lamport under the 99% floor -> rejected', $r === 'payment amount is below the quoted fee', $r);

// ---- every template against mint accounts simulated on the real programs ------
// scripts/tests/fixtures/solana-simulated-mints.json: simulateTransaction output on
// Devnet and mainnet (node scripts/tests/solana-bundle.test.mjs --devnet --mainnet --write-fixture).
$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/solana-simulated-mints.json'), true, 512, JSON_BIGINT_AS_STRING);
$sims = $fixture['mints'] ?? [];
check('fixture: 6 templates x 2 option sets x Devnet + mainnet', count($sims) === 24
    && count(array_unique(array_column($sims, 'template'))) === 6 && count(array_unique(array_column($sims, 'cluster'))) === 2, count($sims));
foreach ($sims as $m) {
    $label = "{$m['cluster']} {$m['template']} ({$m['variant']})";
    $cfg = cc_sol_token_config($m['template'], $m['options'], $m['supply'], (int) $m['decimals']);
    $js = $m['config'];
    check("$label: PHP and bundle agree on the options", $cfg['transfer_fee_bps'] === $js['transferFeeBps']
        && $cfg['transfer_fee_max_base'] === $js['transferFeeMax'] && $cfg['metadata_uri'] === $js['metadataUri']
        && $cfg['non_transferable'] === $js['nonTransferable'] && $cfg['revoke_mint_authority'] === $js['revokeMintAuthority']
        && $cfg['freeze_authority'] === $js['freezeAuthority'] && $cfg['interest_rate_bps'] === $js['interestRateBps']
        && $cfg['permanent_delegate'] === $js['permanentDelegate'] && $cfg['pausable'] === $js['pausable']
        && $cfg['fee_withdraw_wallet'] === $js['feeWithdrawWallet'] && $cfg['supply_base'] === $js['supplyBase']
        && json_encode($cfg['allocations']) === json_encode($js['allocations']));
    $program = cc_sol_template_program($m['template']);
    $tx = mintTx($m['payer'], $m['mint'], $program);
    foreach (['owner' => $m['payer']] + $m['wallets'] as $key => $wallet) {
        $tx['meta']['postTokenBalances'][] = ['mint' => $m['mint'], 'owner' => $wallet, 'uiTokenAmount' => ['amount' => (string) $m['amounts'][$key]]];
    }
    $acct = ['context' => ['slot' => 1], 'value' => $m['account']];
    $rpcM = ['getTransaction' => [$SIG => $tx], 'getAccountInfo' => [$m['mint'] => $acct]];
    $exp = $cfg + ['user_wallet' => $m['payer'], 'name' => $m['name'], 'symbol' => $m['symbol']];
    $r = cc_sol_verify_mint(rpc($rpcM), $SIG, $m['mint'], $exp);
    check("$label: verifier accepts the real simulated mint", $r['ok'] === true, $r);
    $flip = $exp; $flip['revoke_mint_authority'] = !$flip['revoke_mint_authority'];
    check("$label: wrong mint-authority expectation rejected", cc_sol_verify_mint(rpc($rpcM), $SIG, $m['mint'], $flip)['ok'] === false);
    $flip = $exp; $flip['freeze_authority'] = !$flip['freeze_authority'];
    check("$label: wrong freeze-authority expectation rejected", cc_sol_verify_mint(rpc($rpcM), $SIG, $m['mint'], $flip)['ok'] === false);
    if ($program === CC_SOL_TOKEN_2022_PROGRAM) {
        $flip = $exp; $flip['pausable'] = !$flip['pausable'];
        check("$label: extension set must match exactly", cc_sol_verify_mint(rpc($rpcM), $SIG, $m['mint'], $flip)['reason'] === 'mint extensions do not match');
    }
    if ($cfg['allocations']) {
        $short = $rpcM; $short['getTransaction'][$SIG]['meta']['postTokenBalances'] = array_slice($tx['meta']['postTokenBalances'], 0, 1);
        check("$label: missing allocation rejected", str_ends_with((string) cc_sol_verify_mint(rpc($short), $SIG, $m['mint'], $exp)['reason'], 'allocation was not minted'));
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
