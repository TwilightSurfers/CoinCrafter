<?php
/**
 * craft/includes/solana.php
 *
 * Solana helpers shared by api/deploy-token.php, api/estimate-gas.php and the
 * page. Pure functions: no DB and no globals, so scripts/tests can load this
 * file alone. Every RPC call goes through a callable
 *   fn(string $method, array $params): mixed   (returns JSON-RPC "result")
 *
 * Base58 values (wallets, mints, signatures) are case-sensitive. Never
 * lowercase them.
 */

const CC_SOL_U64_MAX = '18446744073709551615';
const CC_SOL_TOKEN_PROGRAM = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';
const CC_SOL_TOKEN_2022_PROGRAM = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';
/** Solana chains that accept deployments. SOL (mainnet) stays "coming soon" until Devnet is signed off. */
const CC_SOL_ENABLED_CHAINS = ['SOLDEV'];
/** Solana templates with a real mint flow, and the token program each one uses. */
const CC_SOL_TEMPLATE_PROGRAMS = [
    'BASIC_SPL_TOKEN' => CC_SOL_TOKEN_PROGRAM,
    'BASIC_TOKEN_2022' => CC_SOL_TOKEN_2022_PROGRAM,
];
/** Accept a fee payment of at least this share of the quote (basis points). */
const CC_SOL_FEE_TOLERANCE_BPS = 9900;
const CC_SOL_MAX_DECIMALS = 9;
const CC_SOL_FAUCET_URL = 'https://faucet.solana.com/';

function cc_sol_chain_enabled(string $chainId): bool {
    return in_array($chainId, CC_SOL_ENABLED_CHAINS, true);
}

function cc_sol_template_enabled(string $templateId): bool {
    return isset(CC_SOL_TEMPLATE_PROGRAMS[$templateId]);
}

function cc_sol_is_address(string $value): bool {
    return (bool) preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $value);
}

/** A transaction signature: 64 bytes, base58 (usually 87-88 characters). */
function cc_sol_is_signature(string $value): bool {
    return (bool) preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $value);
}

/** Compare two non-negative base-10 integer strings. Returns -1, 0 or 1. */
function cc_sol_dec_cmp(string $a, string $b): int {
    $a = ltrim($a, '0') ?: '0';
    $b = ltrim($b, '0') ?: '0';
    if (strlen($a) !== strlen($b)) {
        return strlen($a) <=> strlen($b);
    }
    return strcmp($a, $b) <=> 0;
}

/** supply * 10^decimals as a base-10 string (supply is a validated positive integer string). */
function cc_sol_base_units(string $supply, int $decimals): string {
    return (ltrim($supply, '0') ?: '0') . str_repeat('0', $decimals);
}

/** True when supply * 10^decimals fits in a u64 token amount. */
function cc_sol_supply_fits_u64(string $supply, int $decimals): bool {
    if (!preg_match('/^[1-9][0-9]*$/', $supply) || $decimals < 0 || $decimals > CC_SOL_MAX_DECIMALS) {
        return false;
    }
    return cc_sol_dec_cmp(cc_sol_base_units($supply, $decimals), CC_SOL_U64_MAX) <= 0;
}

/** Query string a chain's explorer needs ('?cluster=devnet' for Solana Devnet). */
function cc_explorer_suffix(string $chainId): string {
    return $chainId === 'SOLDEV' ? '?cluster=devnet' : '';
}

/** Explorer URL for an address or tx: {base}/{kind}/{id}{suffix}. */
function cc_explorer_link(string $base, string $chainId, string $kind, string $id): string {
    return rtrim($base, '/') . '/' . $kind . '/' . rawurlencode($id) . cc_explorer_suffix($chainId);
}

/** Quoted fee in lamports for a USD amount at a SOL price. */
function cc_sol_quote_lamports(float $feeUsd, float $solPriceUsd): string {
    if ($feeUsd <= 0 || $solPriceUsd <= 0) {
        throw new InvalidArgumentException('Fee and SOL price must be positive');
    }
    return (string) (int) round($feeUsd / $solPriceUsd * 1e9);
}

function cc_sol_min_accepted_lamports(string $quotedLamports): int {
    if (!preg_match('/^[1-9][0-9]{0,17}$/', $quotedLamports)) {
        throw new InvalidArgumentException('Stored fee amount is malformed');
    }
    return intdiv((int) $quotedLamports * CC_SOL_FEE_TOLERANCE_BPS, 10000);
}

/**
 * Why a fee tx hash may not be recorded, or null when it may.
 * $usedElsewhere: another deployment already holds this hash.
 */
function cc_fee_tx_reuse_reason(?string $recorded, string $new, bool $usedElsewhere): ?string {
    if ($recorded !== null && $recorded !== '' && $recorded !== $new) {
        return 'A different fee payment is already recorded for this deployment';
    }
    if ($usedElsewhere) {
        return 'This fee transaction was already used for another deployment';
    }
    return null;
}

function cc_sol_get_transaction(callable $rpc, string $signature): ?array {
    $tx = $rpc('getTransaction', [$signature, [
        'encoding' => 'jsonParsed',
        'commitment' => 'confirmed',
        'maxSupportedTransactionVersion' => 0,
    ]]);
    return is_array($tx) ? $tx : null;
}

/** Account keys of a jsonParsed transaction as [['pubkey'=>, 'signer'=>bool], ...]. */
function cc_sol_account_keys(array $tx): array {
    $keys = [];
    foreach ($tx['transaction']['message']['accountKeys'] ?? [] as $key) {
        if (is_string($key)) {
            $keys[] = ['pubkey' => $key, 'signer' => false];
        } elseif (is_array($key) && isset($key['pubkey'])) {
            $keys[] = ['pubkey' => (string) $key['pubkey'], 'signer' => !empty($key['signer'])];
        }
    }
    return $keys;
}

/**
 * Verify a SOL platform fee payment.
 * Returns 'ok', 'pending', or a human-readable rejection reason.
 */
function cc_sol_verify_fee(callable $rpc, string $signature, string $userWallet, string $feeWallet,
                           string $quotedLamports, ?int $notBefore = null): string {
    if (!cc_sol_is_signature($signature)) {
        return 'invalid transaction signature';
    }
    $tx = cc_sol_get_transaction($rpc, $signature);
    if ($tx === null) {
        return 'pending';
    }
    if (!array_key_exists('err', $tx['meta'] ?? []) || $tx['meta']['err'] !== null) {
        return 'transaction failed on-chain';
    }
    $keys = cc_sol_account_keys($tx);
    if (($keys[0]['pubkey'] ?? '') !== $userWallet) {
        return 'payment was not sent from the deploying wallet';
    }
    $index = null;
    foreach ($keys as $i => $key) {
        if ($key['pubkey'] === $feeWallet) {
            $index = $i;
            break;
        }
    }
    if ($index === null) {
        return 'payment was not sent to the platform fee wallet';
    }
    $pre = $tx['meta']['preBalances'][$index] ?? null;
    $post = $tx['meta']['postBalances'][$index] ?? null;
    if (!is_int($pre) || !is_int($post)) {
        return 'payment was not sent to the platform fee wallet';
    }
    if ($post - $pre < cc_sol_min_accepted_lamports($quotedLamports)) {
        return 'payment amount is below the quoted fee';
    }
    if ($notBefore !== null && isset($tx['blockTime']) && (int) $tx['blockTime'] < $notBefore) {
        return 'payment was made before this deployment was created';
    }
    return 'ok';
}

/** Parsed Token-2022 extensions keyed by name ('transferFeeConfig', 'tokenMetadata', ...). */
function cc_sol_mint_extensions(array $info): array {
    $out = [];
    foreach ($info['extensions'] ?? [] as $ext) {
        if (is_array($ext) && isset($ext['extension'])) {
            $out[$ext['extension']] = $ext['state'] ?? [];
        }
    }
    return $out;
}

/**
 * Verify a mint transaction and the mint account it created.
 *
 * $expect keys: user_wallet, template_id, decimals (int), supply_base (string),
 * and for BASIC_TOKEN_2022: transfer_fee_bps (int|null), name, symbol.
 * Returns ['ok' => true, 'slot' => int, 'fee' => int] or ['ok' => false, 'reason' => string]
 * ('pending' when the tx is not confirmed yet).
 */
function cc_sol_verify_mint(callable $rpc, string $signature, string $mint, array $expect): array {
    $fail = fn(string $reason) => ['ok' => false, 'reason' => $reason];

    if (!cc_sol_is_signature($signature) || !cc_sol_is_address($mint)) {
        return $fail('invalid signature or mint address');
    }
    $program = CC_SOL_TEMPLATE_PROGRAMS[$expect['template_id'] ?? ''] ?? null;
    if ($program === null) {
        return $fail('template is not available on Solana yet');
    }

    $tx = cc_sol_get_transaction($rpc, $signature);
    if ($tx === null) {
        return $fail('pending');
    }
    if (!array_key_exists('err', $tx['meta'] ?? []) || $tx['meta']['err'] !== null) {
        return $fail('mint transaction failed on-chain');
    }
    $keys = cc_sol_account_keys($tx);
    if (($keys[0]['pubkey'] ?? '') !== $expect['user_wallet']) {
        return $fail('mint transaction was not paid by the deploying wallet');
    }
    $mintSigned = false;
    foreach ($keys as $key) {
        if ($key['pubkey'] === $mint && $key['signer']) {
            $mintSigned = true;
        }
    }
    if (!$mintSigned) {
        return $fail('mint account was not created by this transaction');
    }
    $initialized = false;
    foreach ($tx['transaction']['message']['instructions'] ?? [] as $ix) {
        $type = $ix['parsed']['type'] ?? '';
        if (($ix['programId'] ?? '') === $program
            && in_array($type, ['initializeMint', 'initializeMint2'], true)
            && ($ix['parsed']['info']['mint'] ?? '') === $mint) {
            $initialized = true;
        }
    }
    if (!$initialized) {
        return $fail('transaction did not initialize this mint with the expected token program');
    }

    $account = $rpc('getAccountInfo', [$mint, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']]);
    $value = is_array($account) ? ($account['value'] ?? null) : null;
    if (!is_array($value)) {
        return $fail('pending');
    }
    if (($value['owner'] ?? '') !== $program) {
        return $fail('mint is owned by the wrong token program');
    }
    $parsed = $value['data']['parsed'] ?? null;
    if (!is_array($parsed) || ($parsed['type'] ?? '') !== 'mint') {
        return $fail('account is not a token mint');
    }
    $info = $parsed['info'] ?? [];
    if ((int) ($info['decimals'] ?? -1) !== (int) $expect['decimals']) {
        return $fail('mint decimals do not match');
    }
    if ((string) ($info['supply'] ?? '') !== (string) $expect['supply_base']) {
        return $fail('mint supply does not match');
    }
    if (($info['mintAuthority'] ?? null) !== $expect['user_wallet']) {
        return $fail('mint authority is not the deploying wallet');
    }

    if ($program === CC_SOL_TOKEN_2022_PROGRAM) {
        $ext = cc_sol_mint_extensions($info);
        $bps = $expect['transfer_fee_bps'] ?? null;
        if ($bps !== null) {
            $fee = $ext['transferFeeConfig']['newerTransferFee']['transferFeeBasisPoints'] ?? null;
            if ((int) $fee !== (int) $bps || $fee === null) {
                return $fail('transfer fee does not match');
            }
        }
        $meta = $ext['tokenMetadata'] ?? null;
        if (!is_array($meta) || ($meta['name'] ?? null) !== $expect['name'] || ($meta['symbol'] ?? null) !== $expect['symbol']) {
            return $fail('on-chain token metadata does not match');
        }
        if (($ext['metadataPointer']['metadataAddress'] ?? null) !== $mint) {
            return $fail('metadata pointer does not point at the mint');
        }
    }

    return ['ok' => true, 'slot' => (int) ($tx['slot'] ?? 0), 'fee' => (int) ($tx['meta']['fee'] ?? 0)];
}
