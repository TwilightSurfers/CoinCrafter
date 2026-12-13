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
/** Solana chains that accept deployments: Devnet (free) and mainnet (paid in SOL). */
const CC_SOL_ENABLED_CHAINS = ['SOLDEV', 'SOL'];
/** Template ids, token programs and wired options: craft/contracts/solana-templates.json. */
const CC_SOL_TEMPLATES_FILE = __DIR__ . '/../contracts/solana-templates.json';
const CC_SOL_PROGRAM_IDS = ['spl' => CC_SOL_TOKEN_PROGRAM, 'token2022' => CC_SOL_TOKEN_2022_PROGRAM];
/** Accept a fee payment of at least this share of the quote (basis points). */
const CC_SOL_FEE_TOLERANCE_BPS = 9900;
const CC_SOL_MAX_DECIMALS = 9;
const CC_SOL_FAUCET_URL = 'https://faucet.solana.com/';

function cc_sol_chain_enabled(string $chainId): bool {
    return in_array($chainId, CC_SOL_ENABLED_CHAINS, true);
}

/** The parsed solana-templates.json (same file the browser bundle is built from). */
function cc_sol_spec(): array {
    static $spec = null;
    if ($spec === null) {
        $spec = json_decode((string) file_get_contents(CC_SOL_TEMPLATES_FILE), true);
        if (!is_array($spec) || !is_array($spec['templates'] ?? null)) {
            throw new RuntimeException('solana-templates.json is missing or invalid');
        }
    }
    return $spec;
}

function cc_sol_template_enabled(string $templateId): bool {
    return isset(cc_sol_spec()['templates'][$templateId]);
}

/** Token program address for a template, or null. */
function cc_sol_template_program(string $templateId): ?string {
    $program = cc_sol_spec()['templates'][$templateId]['program'] ?? null;
    return $program === null ? null : (CC_SOL_PROGRAM_IDS[$program] ?? null);
}

/** Percent string ("2.5") to basis points within [min, max]; throws otherwise. */
function cc_sol_percent_bps($value, string $label, int $min, int $max): int {
    $raw = trim((string) $value);
    if (!preg_match('/^[0-9]{1,2}(\.[0-9]{1,2})?$/', $raw)) {
        throw new InvalidArgumentException("$label must be a percentage");
    }
    $bps = (int) round(((float) $raw) * 100);
    if ($bps < $min || $bps > $max) {
        throw new InvalidArgumentException("$label must be " . ($min / 100) . '-' . ($max / 100) . '%');
    }
    return $bps;
}

/**
 * Normalized, validated options for one Solana template from raw form values.
 * Mirrors tokenConfig() in scripts/solana/entry.mjs: options a template does not
 * list in solana-templates.json are ignored. Throws InvalidArgumentException.
 * 'fields' is the canonical raw subset to store, so verification can rebuild this.
 */
function cc_sol_token_config(string $templateId, array $raw, string $totalSupply, int $decimals): array {
    $spec = cc_sol_spec();
    $tpl = $spec['templates'][$templateId] ?? null;
    if ($tpl === null) {
        throw new InvalidArgumentException('This Solana template is not available.');
    }
    $limits = $spec['limits'];
    $has = fn(string $f) => in_array($f, $tpl['features'], true);
    $blank = fn($v) => $v === null || trim((string) $v) === '';
    $on = fn($v) => in_array($v, [true, 1, '1', 'on', 'true'], true);
    if (!cc_sol_supply_fits_u64($totalSupply, $decimals)) {
        throw new InvalidArgumentException('Initial supply × 10^decimals is larger than Solana allows (18,446,744,073,709,551,615). Lower the supply or the decimals.');
    }
    $supplyBase = cc_sol_base_units($totalSupply, $decimals);
    $fields = [];

    $feeBps = null;
    if ($has('transfer_fee')) {
        $v = $raw['transfer_fee'] ?? null;
        if (!empty($tpl['transfer_fee_required']) || !($blank($v) || trim((string) $v) === '0')) {
            $feeBps = cc_sol_percent_bps($v, 'Transfer fee', $limits['transfer_fee_bps_min'], $limits['transfer_fee_bps_max']);
            $fields['transfer_fee'] = trim((string) $v);
        }
    }
    $feeMax = $feeBps === null ? null : $supplyBase;
    if ($feeBps !== null && $has('transfer_fee_max') && !$blank($raw['transfer_fee_max'] ?? null)) {
        $max = trim((string) $raw['transfer_fee_max']);
        if (!cc_sol_supply_fits_u64($max, $decimals)) {
            throw new InvalidArgumentException('Maximum transfer fee must be a whole number of tokens that fits on Solana');
        }
        $feeMax = cc_sol_base_units($max, $decimals);
        $fields['transfer_fee_max'] = $max;
    }
    $uri = '';
    if ($has('metadata_uri') && !$blank($raw['metadata_uri'] ?? null)) {
        $uri = trim((string) $raw['metadata_uri']);
        if (!preg_match('@' . $limits['metadata_uri_pattern'] . '@', $uri)) {
            throw new InvalidArgumentException('Metadata URI must be an https:// link (up to 120 characters)');
        }
        $fields['metadata_uri'] = $uri;
    }
    $allocations = [];
    foreach (['treasury', 'staking'] as $key) {
        if (!$has($key . '_wallet')) {
            continue;
        }
        $wallet = $blank($raw[$key . '_wallet'] ?? null) ? '' : trim((string) $raw[$key . '_wallet']);
        $bps = $blank($raw[$key . '_percent'] ?? null) ? 0
            : cc_sol_percent_bps($raw[$key . '_percent'], "$key allocation", 0, $limits['allocation_bps_max']);
        if ($bps > 0 && $wallet === '') {
            throw new InvalidArgumentException("Enter the $key wallet for its allocation");
        }
        if ($wallet !== '' && !cc_sol_is_address($wallet)) {
            throw new InvalidArgumentException("Invalid $key wallet address");
        }
        if ($wallet !== '') {
            $fields[$key . '_wallet'] = $wallet;
        }
        if ($bps > 0) {
            $fields[$key . '_percent'] = trim((string) $raw[$key . '_percent']);
            $allocations[] = ['key' => $key, 'wallet' => $wallet, 'bps' => $bps];
        }
    }
    $rate = 0;
    if ($has('interest_rate') && !$blank($raw['interest_rate'] ?? null)) {
        $rate = cc_sol_percent_bps($raw['interest_rate'], 'Interest rate', 0, $limits['interest_rate_bps_max']);
        if ($rate > 0) {
            $fields['interest_rate'] = trim((string) $raw['interest_rate']);
        }
    }
    $flags = [];
    foreach (['non_transferable', 'revoke_mint_authority', 'freeze_authority', 'permanent_delegate', 'pausable'] as $flag) {
        $flags[$flag] = $has($flag) && $on($raw[$flag] ?? null);
        if ($flags[$flag]) {
            $fields[$flag] = '1';
        }
    }
    $treasury = $fields['treasury_wallet'] ?? null;

    return [
        'template' => $templateId,
        'program' => CC_SOL_PROGRAM_IDS[$tpl['program']],
        'decimals' => $decimals,
        'supply_base' => $supplyBase,
        'transfer_fee_bps' => $feeBps,
        'transfer_fee_max_base' => $feeMax,
        'fee_withdraw_wallet' => $feeBps !== null && $has('treasury_wallet') ? $treasury : null,
        'metadata_uri' => $uri,
        'non_transferable' => $flags['non_transferable'],
        'revoke_mint_authority' => $flags['revoke_mint_authority'],
        'freeze_authority' => $flags['freeze_authority'],
        'interest_rate_bps' => $rate > 0 ? $rate : null,
        'permanent_delegate' => $flags['permanent_delegate'],
        'pausable' => $flags['pausable'],
        'allocations' => $allocations,
        'fields' => $fields,
    ];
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

/** Token amount (base units) a wallet holds of $mint after the tx, from meta.postTokenBalances. */
function cc_sol_post_balance(array $tx, string $mint, string $owner): string {
    $total = '0';
    foreach ($tx['meta']['postTokenBalances'] ?? [] as $b) {
        if (($b['mint'] ?? '') === $mint && ($b['owner'] ?? '') === $owner) {
            $amount = (string) ($b['uiTokenAmount']['amount'] ?? '0');
            if (preg_match('/^[0-9]+$/', $amount)) {
                $total = cc_sol_dec_add($total, $amount);
            }
        }
    }
    return $total;
}

/** Sum of two non-negative base-10 integer strings (u64 amounts can exceed PHP_INT_MAX). */
function cc_sol_dec_add(string $a, string $b): string {
    $out = '';
    $carry = 0;
    for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry; $i--, $j--) {
        $v = ($i >= 0 ? (int) $a[$i] : 0) + ($j >= 0 ? (int) $b[$j] : 0) + $carry;
        $out = ($v % 10) . $out;
        $carry = intdiv($v, 10);
    }
    return ltrim($out, '0') ?: '0';
}

/** floor(base * bps / 10000) for a decimal string base and int bps (no big-number library). */
function cc_sol_share(string $base, int $bps): string {
    if (strlen($base) <= 14) {
        return (string) intdiv((int) $base * $bps, 10000);
    }
    // base * bps can exceed PHP_INT_MAX: long-multiply by bps, then drop 4 digits.
    $carry = 0; $out = '';
    for ($i = strlen($base) - 1; $i >= 0; $i--) {
        $v = ((int) $base[$i]) * $bps + $carry;
        $out = ($v % 10) . $out;
        $carry = intdiv($v, 10);
    }
    $out = ($carry > 0 ? (string) $carry : '') . $out;
    $out = strlen($out) > 4 ? substr($out, 0, -4) : '0';
    return ltrim($out, '0') ?: '0';
}

/**
 * Verify a mint transaction and the mint account it created.
 *
 * $expect: user_wallet, name, symbol, plus a config from cc_sol_token_config()
 * (template, program, decimals, supply_base, transfer_fee_bps, transfer_fee_max_base,
 * fee_withdraw_wallet, metadata_uri, non_transferable, revoke_mint_authority,
 * freeze_authority, interest_rate_bps, permanent_delegate, pausable, allocations).
 * Every option is checked against the chain, and a Token-2022 mint must carry exactly
 * the extensions the config asked for.
 * Returns ['ok' => true, 'slot' => int, 'fee' => int] or ['ok' => false, 'reason' => string]
 * ('pending' when the tx is not confirmed yet).
 */
function cc_sol_verify_mint(callable $rpc, string $signature, string $mint, array $expect): array {
    $fail = fn(string $reason) => ['ok' => false, 'reason' => $reason];

    if (!cc_sol_is_signature($signature) || !cc_sol_is_address($mint)) {
        return $fail('invalid signature or mint address');
    }
    $program = cc_sol_template_program((string) ($expect['template'] ?? ''));
    if ($program === null || ($expect['program'] ?? null) !== $program) {
        return $fail('template is not available on Solana');
    }
    $user = (string) $expect['user_wallet'];

    $tx = cc_sol_get_transaction($rpc, $signature);
    if ($tx === null) {
        return $fail('pending');
    }
    if (!array_key_exists('err', $tx['meta'] ?? []) || $tx['meta']['err'] !== null) {
        return $fail('mint transaction failed on-chain');
    }
    $keys = cc_sol_account_keys($tx);
    if (($keys[0]['pubkey'] ?? '') !== $user) {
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
    $wantMintAuthority = !empty($expect['revoke_mint_authority']) ? null : $user;
    if (($info['mintAuthority'] ?? null) !== $wantMintAuthority) {
        return $fail($wantMintAuthority === null ? 'mint authority was not revoked' : 'mint authority is not the deploying wallet');
    }
    $wantFreeze = !empty($expect['freeze_authority']) ? $user : null;
    if (($info['freezeAuthority'] ?? null) !== $wantFreeze) {
        return $fail('freeze authority does not match');
    }

    if ($program === CC_SOL_TOKEN_2022_PROGRAM) {
        $ext = cc_sol_mint_extensions($info);
        $want = ['metadataPointer', 'tokenMetadata'];
        if (($expect['transfer_fee_bps'] ?? null) !== null) $want[] = 'transferFeeConfig';
        if (!empty($expect['non_transferable'])) $want[] = 'nonTransferable';
        if (($expect['interest_rate_bps'] ?? null) !== null) $want[] = 'interestBearingConfig';
        if (!empty($expect['permanent_delegate'])) $want[] = 'permanentDelegate';
        if (!empty($expect['pausable'])) $want[] = 'pausableConfig';
        $have = array_keys($ext);
        sort($want);
        sort($have);
        if ($want !== $have) {
            return $fail('mint extensions do not match');
        }
        if (($expect['transfer_fee_bps'] ?? null) !== null) {
            $tf = $ext['transferFeeConfig'];
            $fee = $tf['newerTransferFee'] ?? [];
            if ((int) ($fee['transferFeeBasisPoints'] ?? -1) !== (int) $expect['transfer_fee_bps']) {
                return $fail('transfer fee does not match');
            }
            if ((string) ($fee['maximumFee'] ?? '') !== (string) $expect['transfer_fee_max_base']) {
                return $fail('maximum transfer fee does not match');
            }
            $withdraw = !empty($expect['fee_withdraw_wallet']) ? (string) $expect['fee_withdraw_wallet'] : $user;
            if (($tf['transferFeeConfigAuthority'] ?? null) !== $user || ($tf['withdrawWithheldAuthority'] ?? null) !== $withdraw) {
                return $fail('transfer fee authorities do not match');
            }
        }
        $meta = $ext['tokenMetadata'];
        if (($meta['name'] ?? null) !== $expect['name'] || ($meta['symbol'] ?? null) !== $expect['symbol']
            || ($meta['uri'] ?? '') !== (string) ($expect['metadata_uri'] ?? '')) {
            return $fail('on-chain token metadata does not match');
        }
        if (($ext['metadataPointer']['metadataAddress'] ?? null) !== $mint) {
            return $fail('metadata pointer does not point at the mint');
        }
        if (($expect['interest_rate_bps'] ?? null) !== null
            && ((int) ($ext['interestBearingConfig']['currentRate'] ?? -1) !== (int) $expect['interest_rate_bps']
                || ($ext['interestBearingConfig']['rateAuthority'] ?? null) !== $user)) {
            return $fail('interest rate does not match');
        }
        if (!empty($expect['permanent_delegate']) && ($ext['permanentDelegate']['delegate'] ?? null) !== $user) {
            return $fail('permanent delegate does not match');
        }
        if (!empty($expect['pausable'])
            && (($ext['pausableConfig']['authority'] ?? null) !== $user || !empty($ext['pausableConfig']['paused']))) {
            return $fail('pause authority does not match');
        }
    }

    foreach ($expect['allocations'] ?? [] as $a) {
        $need = cc_sol_share((string) $expect['supply_base'], (int) $a['bps']);
        if (cc_sol_dec_cmp(cc_sol_post_balance($tx, $mint, (string) $a['wallet']), $need) < 0) {
            return $fail($a['key'] . ' allocation was not minted');
        }
    }

    return ['ok' => true, 'slot' => (int) ($tx['slot'] ?? 0), 'fee' => (int) ($tx['meta']['fee'] ?? 0)];
}
