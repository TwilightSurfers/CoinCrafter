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
check('only SOLDEV enabled; SOL mainnet still coming soon', cc_sol_chain_enabled('SOLDEV') && !cc_sol_chain_enabled('SOL'));
check('only Basic SPL + Basic Token-2022 enabled', cc_sol_template_enabled('BASIC_SPL_TOKEN') && cc_sol_template_enabled('BASIC_TOKEN_2022') && !cc_sol_template_enabled('ADVANCED_SPL_TOKEN') && !cc_sol_template_enabled('PREMIUM_TOKEN_2022'));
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
$expectSpl = ['user_wallet' => $USER, 'template_id' => 'BASIC_SPL_TOKEN', 'decimals' => 6, 'supply_base' => '1000000000000'];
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
check('mint: Advanced template refused', cc_sol_verify_mint(rpc($good), $SIG, $MINT, ['template_id' => 'ADVANCED_SPL_TOKEN'] + $expectSpl)['reason'] === 'template is not available on Solana yet');

$info22 = ['decimals' => 9, 'supply' => '1000000000000000000', 'mintAuthority' => $USER, 'freezeAuthority' => null, 'isInitialized' => true,
    'extensions' => [
        ['extension' => 'transferFeeConfig', 'state' => ['transferFeeConfigAuthority' => $USER, 'withdrawWithheldAuthority' => $USER, 'withheldAmount' => 0,
            'olderTransferFee' => ['epoch' => 800, 'maximumFee' => 1000000000000000000, 'transferFeeBasisPoints' => 250],
            'newerTransferFee' => ['epoch' => 800, 'maximumFee' => 1000000000000000000, 'transferFeeBasisPoints' => 250]]],
        ['extension' => 'metadataPointer', 'state' => ['authority' => $USER, 'metadataAddress' => $MINT]],
        ['extension' => 'tokenMetadata', 'state' => ['updateAuthority' => $USER, 'mint' => $MINT, 'name' => 'Surf Token 2022', 'symbol' => 'SURF', 'uri' => '', 'additionalMetadata' => []]],
    ]];
$expect22 = ['user_wallet' => $USER, 'template_id' => 'BASIC_TOKEN_2022', 'decimals' => 9, 'supply_base' => '1000000000000000000',
    'transfer_fee_bps' => 250, 'name' => 'Surf Token 2022', 'symbol' => 'SURF'];
$good22 = ['getTransaction' => [$SIG => mintTx($USER, $MINT, CC_SOL_TOKEN_2022_PROGRAM)], 'getAccountInfo' => [$MINT => mintAccount(CC_SOL_TOKEN_2022_PROGRAM, $info22)]];
$r = cc_sol_verify_mint(rpc($good22), $SIG, $MINT, $expect22);
check('mint 2022: transfer fee + metadata pointer + on-chain name/symbol -> ok', $r['ok'] === true, $r);
check('mint 2022: wrong transfer fee bps -> rejected', cc_sol_verify_mint(rpc($good22), $SIG, $MINT, ['transfer_fee_bps' => 300] + $expect22)['reason'] === 'transfer fee does not match');
check('mint 2022: wrong on-chain name -> rejected', cc_sol_verify_mint(rpc($good22), $SIG, $MINT, ['name' => 'Other'] + $expect22)['reason'] === 'on-chain token metadata does not match');
$bad = $good22; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_2022_PROGRAM, ['extensions' => array_slice($info22['extensions'], 0, 2)] + $info22);
check('mint 2022: missing TokenMetadata -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expect22)['reason'] === 'on-chain token metadata does not match');
$bad = $good22; $bad['getAccountInfo'][$MINT] = mintAccount(CC_SOL_TOKEN_PROGRAM, $info22);
check('mint 2022: classic SPL mint passed off as Token-2022 -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expect22)['reason'] === 'mint is owned by the wrong token program');
$bad = $good22; $bad['getTransaction'][$SIG] = mintTx($USER, $MINT, CC_SOL_TOKEN_PROGRAM);
check('mint 2022: initialized by Tokenkeg -> rejected', cc_sol_verify_mint(rpc($bad), $SIG, $MINT, $expect22)['reason'] === 'transaction did not initialize this mint with the expected token program');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
