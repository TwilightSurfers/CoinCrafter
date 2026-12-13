<?php
/**
 * Token Deployment API Endpoint
 *
 * Actions:
 * - create_deployment: create (or resume, by idempotency_key) a deployment record
 *                      and return the server-quoted platform fee
 * - record_fee:        persist the fee tx hash at once, then verify it on-chain
 * - update_deployment: record the deploy result (owner only, verified on-chain)
 * - get_deployment:    deployment details (owner only)
 *
 * The platform fee is quoted, stored and verified on the server. The browser
 * only pays the quoted amount to the quoted wallet and reports the tx hash.
 *
 * EVM amounts are wei and hashes are lowercase 0x hex. Solana amounts are
 * lamports and signatures/mints are base58, which is case-sensitive.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/solana.php';
require_once __DIR__ . '/../includes/tax-limits.php';

header('Content-Type: application/json');
// Same-origin only: no CORS headers (see api/estimate-gas.php).

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cc_json_error(405, 'Method not allowed');
}

/** Accept a fee payment that is at least this share of the quote (basis points). */
const FEE_TOLERANCE_BPS = 9900;
/** Cron-written prices older than this are not used for quotes. */
const PRICE_MAX_AGE_SECONDS = 7200;

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        throw new Exception('Invalid JSON data');
    }

    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($data['csrf_token'] ?? '');
    if (!is_string($csrf) || !CSRFProtection::validateToken($csrf)) {
        cc_json_error(403, 'Invalid CSRF token');
    }

    $action = InputSanitizer::sanitizeString($data['action'] ?? '');
    switch ($action) {
        case 'create_deployment':
            $result = createDeployment($pdo, $data);
            break;
        case 'record_fee':
            $result = recordFee($pdo, $data);
            break;
        case 'update_deployment':
            $result = updateDeployment($pdo, $data);
            break;
        case 'get_deployment':
            $result = getDeployment($pdo, $data);
            break;
        default:
            throw new Exception('Unknown action');
    }

    echo json_encode($result);
} catch (Throwable $e) {
    error_log('Deployment API Error: ' . $e->getMessage());
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_code' => 'API_ERROR'
    ]);
}

/**
 * Create a deployment record, or return the existing one for the same
 * idempotency key so a retry never creates a second fee obligation.
 */
function createDeployment(PDO $pdo, array $data): array {
    $idempotencyKey = (string) ($data['idempotency_key'] ?? '');
    if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $idempotencyKey)) {
        throw new Exception('A valid idempotency_key is required');
    }

    $stmt = $pdo->prepare('SELECT * FROM deployments WHERE idempotency_key = ?');
    $stmt->execute([$idempotencyKey]);
    $existing = $stmt->fetch();
    if ($existing) {
        $id = (int) $existing['id'];
        if (!cc_owns_deployment($id)) {
            throw new Exception('Deployment belongs to another session');
        }
        return deploymentState($pdo, $existing, getChain($pdo, $existing['chain_id']));
    }

    foreach (['chain_id', 'tier_id', 'template_id', 'token_name', 'token_symbol', 'total_supply', 'user_wallet'] as $field) {
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            throw new Exception("Field '{$field}' is required");
        }
    }

    $chainId = InputSanitizer::sanitizeString($data['chain_id']);
    $tierId = InputSanitizer::sanitizeString($data['tier_id']);
    $templateId = InputSanitizer::sanitizeString($data['template_id']);
    $tokenName = InputSanitizer::sanitizeString($data['token_name']);
    $tokenSymbol = InputSanitizer::sanitizeString($data['token_symbol']);
    $totalSupply = InputSanitizer::sanitizeString($data['total_supply']);
    $userWallet = InputSanitizer::sanitizeString($data['user_wallet']);

    $chain = getChain($pdo, $chainId);
    if ($chain['chain_type'] === 'SOLANA') {
        if (!cc_sol_chain_enabled($chainId)) {
            throw new Exception('Deployments on this Solana network are not available.');
        }
        if (!cc_sol_template_enabled($templateId)) {
            throw new Exception('This Solana template is not available.');
        }
    }

    validateReferences($pdo, $chainId, $tierId, $templateId);
    validateTokenParameters($tokenName, $tokenSymbol, $totalSupply);
    validateWalletAddress($userWallet, $chain['chain_type']);
    $solConfig = null;
    if ($chain['chain_type'] === 'SOLANA') {
        $solConfig = validateSolanaParameters($data, $templateId, $totalSupply);
    } else {
        // Same 25% total the contract constructor enforces; reject before any fee is quoted.
        cc_check_total_tax($templateId, $data);
    }
    checkRateLimit($pdo, $userWallet);

    $quote = quotePlatformFee($pdo, $chain, $tierId);
    $formOptions = buildFormOptions($data, $chain['chain_type'], $solConfig);

    $stmt = $pdo->prepare("
        INSERT INTO deployments (
            user_wallet, chain_id, tier_id, template_id,
            token_name, token_symbol, form_options,
            status, platform_fee_usd, fee_amount, idempotency_key, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, 'PENDING', ?, ?, ?, NOW())
    ");
    $stmt->execute([
        $userWallet, $chainId, $tierId, $templateId,
        $tokenName, $tokenSymbol, json_encode($formOptions),
        $quote['usd'], $quote['amount'], $idempotencyKey
    ]);

    $deploymentId = (int) $pdo->lastInsertId();
    cc_remember_deployment($deploymentId);
    logDeploymentEvent($pdo, $deploymentId, 'CREATED', 'Deployment record created');

    $stmt = $pdo->prepare('SELECT * FROM deployments WHERE id = ?');
    $stmt->execute([$deploymentId]);
    return deploymentState($pdo, $stmt->fetch(), $chain);
}

/**
 * Public state of a deployment, including what the browser must pay.
 */
function deploymentState(PDO $pdo, array $deployment, array $chain): array {
    $feeRequired = !$chain['is_testnet'];
    $isSolana = $chain['chain_type'] === 'SOLANA';
    $amount = $feeRequired ? (string) $deployment['fee_amount'] : '0';
    return [
        'success' => true,
        'deployment_id' => (int) $deployment['id'],
        'status' => $deployment['status'],
        'contract_address' => $deployment['contract_address'],
        'transaction_hash' => $deployment['transaction_hash'],
        'fee' => [
            'required' => $feeRequired,
            'usd' => (float) $deployment['platform_fee_usd'],
            'wei' => $isSolana ? '0' : $amount,
            'lamports' => $isSolana ? $amount : '0',
            'wallet' => $feeRequired ? feeWallet($pdo, $chain) : null,
            'chain_id_hex' => $chain['chain_id_hex'],
            'tx_hash' => $deployment['fee_tx_hash'],
            'verified' => !$feeRequired || !empty($deployment['fee_verified_at']),
        ],
    ];
}

/**
 * Persist the fee tx hash immediately, then verify it on-chain.
 * Safe to call repeatedly; returns pending until the tx is mined.
 */
function recordFee(PDO $pdo, array $data): array {
    $deployment = loadOwnedDeployment($pdo, $data);
    $chain = getChain($pdo, $deployment['chain_id']);

    if ($chain['is_testnet']) {
        throw new Exception('No platform fee is charged on testnets');
    }
    if (!empty($deployment['fee_verified_at'])) {
        return ['success' => true, 'verified' => true, 'pending' => false];
    }

    $txHash = normalizeTxHash((string) ($data['fee_tx_hash'] ?? ''), $chain['chain_type'], 'fee transaction hash');

    $stmt = $pdo->prepare('SELECT id FROM deployments WHERE fee_tx_hash = ? AND id <> ?');
    $stmt->execute([$txHash, $deployment['id']]);
    $reuse = cc_fee_tx_reuse_reason($deployment['fee_tx_hash'], $txHash, (bool) $stmt->fetch());
    if ($reuse !== null) {
        throw new Exception($reuse);
    }

    if (empty($deployment['fee_tx_hash'])) {
        $pdo->prepare('UPDATE deployments SET fee_tx_hash = ? WHERE id = ? AND fee_tx_hash IS NULL')
            ->execute([$txHash, $deployment['id']]);
        logDeploymentEvent($pdo, (int) $deployment['id'], 'FEE_BROADCAST', 'Fee tx recorded: ' . $txHash);
    }

    $check = verifyFeeTransaction($pdo, $chain, $deployment, $txHash);
    if ($check === 'pending') {
        return ['success' => true, 'verified' => false, 'pending' => true];
    }
    if ($check !== 'ok') {
        // Definitive failure: release the hash so the user can pay again.
        $pdo->prepare('UPDATE deployments SET fee_tx_hash = NULL WHERE id = ? AND fee_verified_at IS NULL')
            ->execute([$deployment['id']]);
        logDeploymentEvent($pdo, (int) $deployment['id'], 'FEE_REJECTED', $check);
        throw new Exception('Fee payment could not be verified: ' . $check);
    }

    $pdo->prepare('UPDATE deployments SET fee_verified_at = NOW(), platform_fee_tx_hash = ? WHERE id = ?')
        ->execute([$txHash, $deployment['id']]);
    logDeploymentEvent($pdo, (int) $deployment['id'], 'FEE_VERIFIED', 'Fee verified: ' . $txHash);

    return ['success' => true, 'verified' => true, 'pending' => false];
}

/**
 * Returns 'ok', 'pending', or a human-readable rejection reason.
 */
function verifyFeeTransaction(PDO $pdo, array $chain, array $deployment, string $txHash): string {
    if ($chain['chain_type'] === 'SOLANA') {
        $createdAt = strtotime((string) $deployment['created_at']);
        return cc_sol_verify_fee(solanaRpc($pdo, $chain), $txHash, $deployment['user_wallet'],
            feeWallet($pdo, $chain), (string) $deployment['fee_amount'], $createdAt ? $createdAt - 600 : null);
    }
    $rpc = cc_chain_rpc_url($pdo, $chain);
    $tx = cc_json_rpc($rpc, 'eth_getTransactionByHash', [$txHash]);
    $receipt = cc_json_rpc($rpc, 'eth_getTransactionReceipt', [$txHash]);
    if (!$tx || !$receipt) {
        return 'pending';
    }
    if (($receipt['status'] ?? '') !== '0x1') {
        return 'transaction failed on-chain';
    }
    if (strtolower((string) ($tx['to'] ?? '')) !== strtolower(feeWallet($pdo, $chain))) {
        return 'payment was not sent to the platform fee wallet';
    }
    if (strtolower((string) ($tx['from'] ?? '')) !== strtolower($deployment['user_wallet'])) {
        return 'payment was not sent from the deploying wallet';
    }
    if (!empty($tx['chainId']) && strtolower($tx['chainId']) !== strtolower($chain['chain_id_hex'])) {
        return 'payment was made on a different network';
    }

    $paid = cc_hex_to_dec((string) ($tx['value'] ?? '0x0'));
    $expected = (string) $deployment['fee_amount'];
    $minimum = minimumAcceptedWei($expected);
    if (cc_dec_cmp($paid, $minimum) < 0) {
        return 'payment amount is below the quoted fee';
    }
    return 'ok';
}

/**
 * Quoted fees are stored as whole gwei followed by nine zeros; apply the
 * tolerance at gwei precision so no big-number library is needed.
 */
function minimumAcceptedWei(string $expectedWei): string {
    if (!preg_match('/^[0-9]+000000000$/', $expectedWei)) {
        throw new Exception('Stored fee amount is malformed');
    }
    $gwei = (int) substr($expectedWei, 0, -9);
    $minGwei = intdiv($gwei * FEE_TOLERANCE_BPS, 10000);
    return $minGwei . '000000000';
}

/**
 * Quote the platform fee in the chain's native coin. Fails closed when no
 * fresh price is available; never guesses a price.
 */
function quotePlatformFee(PDO $pdo, array $chain, string $tierId): array {
    $stmt = $pdo->prepare('SELECT platform_fee_usd FROM tiers WHERE id = ?');
    $stmt->execute([$tierId]);
    $tier = $stmt->fetch();
    if (!$tier) {
        throw new Exception('Tier not found for fee calculation');
    }
    $feeUsd = (float) $tier['platform_fee_usd'];

    // Testnets are free: store $0 so Admin totals and PDF receipts show no revenue.
    if ($chain['is_testnet']) {
        return ['usd' => 0.0, 'amount' => '0'];
    }
    if ($feeUsd <= 0) {
        throw new Exception('Platform fee is not configured for this tier');
    }

    $price = nativePriceUsd($pdo, $chain);
    feeWallet($pdo, $chain); // fail before the user is asked to pay
    if ($chain['chain_type'] === 'SOLANA') {
        return ['usd' => $feeUsd, 'amount' => cc_sol_quote_lamports($feeUsd, $price)];
    }
    $gwei = (int) round($feeUsd / $price * 1e9);
    if ($gwei <= 0) {
        throw new Exception('Could not compute the platform fee');
    }

    return ['usd' => $feeUsd, 'amount' => $gwei . '000000000'];
}

function nativePriceUsd(PDO $pdo, array $chain): float {
    $stmt = $pdo->prepare('SELECT native_token_price_usd, UNIX_TIMESTAMP(updated_at) AS ts FROM gas_prices WHERE chain_id = ?');
    $stmt->execute([$chain['id']]);
    $row = $stmt->fetch();
    if ($row && (float) $row['native_token_price_usd'] > 0 && (time() - (int) $row['ts']) <= PRICE_MAX_AGE_SECONDS) {
        return (float) $row['native_token_price_usd'];
    }

    $coinIds = [
        'ETH' => 'ethereum',
        'BNB' => 'binancecoin',
        'MATIC' => 'polygon-ecosystem-token',
        'POL' => 'polygon-ecosystem-token',
        'AVAX' => 'avalanche-2',
        'SOL' => 'solana',
    ];
    $coinId = $coinIds[strtoupper($chain['native_token'])] ?? null;
    if ($coinId) {
        $ch = curl_init("https://api.coingecko.com/api/v3/simple/price?ids={$coinId}&vs_currencies=usd");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10]);
        $body = curl_exec($ch);
        curl_close($ch);
        $price = $body ? (float) (json_decode($body, true)[$coinId]['usd'] ?? 0) : 0;
        if ($price > 0) {
            return $price;
        }
    }
    throw new Exception('Price feed is unavailable right now, so the fee cannot be quoted. Please try again in a few minutes.');
}

function feeWallet(PDO $pdo, array $chain): string {
    if ($chain['chain_type'] === 'SOLANA') {
        $wallet = cc_secure_setting($pdo, 'fees_wallet_solana');
        if (!$wallet || !cc_sol_is_address($wallet) || $wallet === '11111111111111111111111111111111') {
            throw new Exception('Platform fee wallet is not configured. Please contact support.');
        }
        return $wallet;
    }
    $wallet = cc_secure_setting($pdo, 'fees_wallet_evm');
    if (!$wallet || !preg_match('/^0x[a-fA-F0-9]{40}$/', $wallet) || preg_match('/^0x0{40}$/', $wallet)) {
        throw new Exception('Platform fee wallet is not configured. Please contact support.');
    }
    return $wallet;
}

/**
 * Record the deployment result. Only the session that created the record
 * (or an admin) may update it, and SUCCESS is checked against the chain.
 */
function updateDeployment(PDO $pdo, array $data): array {
    $deployment = loadOwnedDeployment($pdo, $data);
    $deploymentId = (int) $deployment['id'];
    $chain = getChain($pdo, $deployment['chain_id']);

    if ($deployment['status'] === 'SUCCESS') {
        throw new Exception('Deployment is already complete');
    }

    $fields = [];
    $values = [];

    if (isset($data['contract_address'])) {
        $contractAddress = InputSanitizer::sanitizeString($data['contract_address']);
        validateWalletAddress($contractAddress, $chain['chain_type']);
        $fields[] = 'contract_address = ?';
        $values[] = $contractAddress;
    }
    if (isset($data['transaction_hash'])) {
        $fields[] = 'transaction_hash = ?';
        $values[] = normalizeTxHash((string) $data['transaction_hash'], $chain['chain_type'], 'transaction hash');
    }
    if (isset($data['donation_tx_hash']) && $data['donation_tx_hash'] !== '') {
        $fields[] = 'donation_tx_hash = ?';
        $values[] = normalizeTxHash((string) $data['donation_tx_hash'], $chain['chain_type'], 'donation transaction hash');
    }
    if (isset($data['gas_used'])) {
        $fields[] = 'gas_used = ?';
        $values[] = preg_replace('/[^0-9]/', '', (string) $data['gas_used']) ?: null;
    }
    if (isset($data['gas_price'])) {
        $fields[] = 'gas_price = ?';
        $values[] = preg_replace('/[^0-9]/', '', (string) $data['gas_price']) ?: null;
    }
    if (isset($data['block_number'])) {
        $fields[] = 'block_number = ?';
        $values[] = intval($data['block_number']) ?: null;
    }
    if (isset($data['error_message'])) {
        $fields[] = 'error_message = ?';
        $values[] = InputSanitizer::sanitizeString($data['error_message'], 1000);
    }

    $status = null;
    if (isset($data['status'])) {
        $status = strtoupper(InputSanitizer::sanitizeString($data['status']));
        if (!in_array($status, ['PENDING', 'SUCCESS', 'FAILED'], true)) {
            throw new Exception('Invalid status');
        }
        if ($status === 'SUCCESS') {
            $proof = assertDeploymentSucceeded($pdo, $chain, $deployment, $data);
            if ($proof !== null) {
                // Solana: record what the chain says, not what the browser sent.
                $fields[] = 'gas_used = ?';
                $values[] = $proof['fee'];
                $fields[] = 'block_number = ?';
                $values[] = $proof['slot'];
            }
            $fields[] = 'deployed_at = NOW()';
        }
        $fields[] = 'status = ?';
        $values[] = $status;
    }

    if (empty($fields)) {
        throw new Exception('No valid update fields provided');
    }

    $values[] = $deploymentId;
    $pdo->prepare('UPDATE deployments SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($values);
    logDeploymentEvent($pdo, $deploymentId, $status ?? 'UPDATED', 'Deployment updated');

    $state = getDeployment($pdo, ['deployment_id' => $deploymentId]);
    $state['message'] = 'Deployment updated successfully';
    return $state;
}

/**
 * SUCCESS requires a verified fee (mainnet) and a mined deploy tx from the
 * user's wallet that created exactly the reported contract (EVM) or mint (Solana).
 * Returns the Solana proof (slot, fee) or null for EVM.
 */
function assertDeploymentSucceeded(PDO $pdo, array $chain, array $deployment, array $data): ?array {
    if (!$chain['is_testnet'] && empty($deployment['fee_verified_at'])) {
        throw new Exception('Platform fee has not been verified for this deployment');
    }
    if ($chain['chain_type'] === 'SOLANA') {
        return assertSolanaMintSucceeded($pdo, $chain, $deployment, $data);
    }
    $txHash = strtolower((string) ($data['transaction_hash'] ?? $deployment['transaction_hash'] ?? ''));
    $contract = strtolower((string) ($data['contract_address'] ?? $deployment['contract_address'] ?? ''));
    if (!preg_match('/^0x[0-9a-f]{64}$/', $txHash) || !preg_match('/^0x[0-9a-f]{40}$/', $contract)) {
        throw new Exception('Transaction hash and contract address are required for a successful deployment');
    }
    $receipt = cc_json_rpc(cc_chain_rpc_url($pdo, $chain), 'eth_getTransactionReceipt', [$txHash]);
    if (!$receipt) {
        throw new Exception('Deployment transaction is not confirmed yet');
    }
    if (($receipt['status'] ?? '') !== '0x1'
        || strtolower((string) ($receipt['contractAddress'] ?? '')) !== $contract
        || strtolower((string) ($receipt['from'] ?? '')) !== strtolower($deployment['user_wallet'])) {
        throw new Exception('Deployment transaction does not match this deployment');
    }
    return null;
}

function assertSolanaMintSucceeded(PDO $pdo, array $chain, array $deployment, array $data): array {
    $signature = (string) ($data['transaction_hash'] ?? $deployment['transaction_hash'] ?? '');
    $mint = (string) ($data['contract_address'] ?? $deployment['contract_address'] ?? '');
    if (!cc_sol_is_signature($signature) || !cc_sol_is_address($mint)) {
        throw new Exception('Transaction signature and mint address are required for a successful deployment');
    }
    $options = json_decode((string) $deployment['form_options'], true) ?: [];
    // Rebuild the config from the stored fields with the same validator that accepted them.
    try {
        $config = cc_sol_token_config((string) $deployment['template_id'], $options,
            (string) ($options['total_supply'] ?? ''), (int) ($options['decimals'] ?? -1));
    } catch (InvalidArgumentException $e) {
        throw new Exception('Stored token options are invalid: ' . $e->getMessage());
    }
    $expect = $config + [
        'user_wallet' => $deployment['user_wallet'],
        'name' => $deployment['token_name'],
        'symbol' => $deployment['token_symbol'],
    ];
    $result = cc_sol_verify_mint(solanaRpc($pdo, $chain), $signature, $mint, $expect);
    if (!$result['ok']) {
        if ($result['reason'] === 'pending') {
            throw new Exception('Mint transaction is not confirmed yet');
        }
        throw new Exception('Mint transaction does not match this deployment: ' . $result['reason']);
    }
    return $result;
}

/** JSON-RPC callable for a Solana chain, in the shape includes/solana.php expects. */
function solanaRpc(PDO $pdo, array $chain): callable {
    $url = cc_chain_rpc_url($pdo, $chain);
    return fn(string $method, array $params) => cc_json_rpc($url, $method, $params);
}

/**
 * Validated tx hash for storage. EVM: lowercase 0x hex. Solana: base58 signature,
 * case preserved (lowercasing a base58 string changes the value).
 */
function normalizeTxHash(string $hash, string $chainType, string $label): string {
    $hash = trim($hash);
    if ($chainType === 'SOLANA') {
        if (!cc_sol_is_signature($hash)) {
            throw new Exception('Invalid Solana ' . $label);
        }
        return $hash;
    }
    $hash = strtolower($hash);
    if (!preg_match('/^0x[0-9a-f]{64}$/', $hash)) {
        throw new Exception('Invalid ' . $label);
    }
    return $hash;
}

function getDeployment(PDO $pdo, array $data): array {
    $deployment = loadOwnedDeployment($pdo, $data);
    $stmt = $pdo->prepare("
        SELECT d.*, c.name AS chain_name, c.explorer_url, c.native_token,
               t.name AS tier_name,
               ct.name AS template_name
        FROM deployments d
        JOIN chains c ON d.chain_id = c.id
        JOIN tiers t ON d.tier_id = t.id
        JOIN contract_templates ct ON d.template_id = ct.id
        WHERE d.id = ?
    ");
    $stmt->execute([$deployment['id']]);
    $row = $stmt->fetch();
    $row['form_options'] = json_decode($row['form_options'], true);
    $row['total_supply'] = $row['form_options']['total_supply'] ?? null;
    unset($row['idempotency_key']);

    return ['success' => true, 'deployment' => $row];
}

function loadOwnedDeployment(PDO $pdo, array $data): array {
    $deploymentId = intval($data['deployment_id'] ?? 0);
    if ($deploymentId <= 0) {
        throw new Exception('Invalid deployment ID');
    }
    if (!cc_owns_deployment($deploymentId) && !cc_is_admin()) {
        cc_json_error(403, 'Not authorized for this deployment');
    }
    $stmt = $pdo->prepare('SELECT * FROM deployments WHERE id = ?');
    $stmt->execute([$deploymentId]);
    $deployment = $stmt->fetch();
    if (!$deployment) {
        throw new Exception('Deployment not found');
    }
    return $deployment;
}

/**
 * Chain row with chain_type normalized to 'EVM' | 'SOLANA'.
 */
function getChain(PDO $pdo, string $chainId): array {
    $stmt = $pdo->prepare("SELECT id, rpc_url, chain_id_hex, native_token, chain_type, is_testnet, status FROM chains WHERE id = ?");
    $stmt->execute([$chainId]);
    $chain = $stmt->fetch();
    if (!$chain || $chain['status'] !== 'ACTIVE') {
        throw new Exception('Invalid chain ID');
    }
    $chain['chain_type'] = strtoupper((string) $chain['chain_type']) === 'SOLANA' ? 'SOLANA' : 'EVM';
    $chain['is_testnet'] = (bool) $chain['is_testnet'];
    return $chain;
}

function validateReferences(PDO $pdo, string $chainId, string $tierId, string $templateId): void {
    $stmt = $pdo->prepare("
        SELECT ac.id FROM available_contracts ac
        JOIN tiers t ON t.id = ac.tier_id AND t.status = 'ACTIVE'
        JOIN contract_templates ct ON ct.id = ac.template_id
        WHERE ac.chain_id = ? AND ac.tier_id = ? AND ac.template_id = ? AND ac.status = 'ACTIVE'
    ");
    $stmt->execute([$chainId, $tierId, $templateId]);
    if (!$stmt->fetch()) {
        throw new Exception('Contract combination not available');
    }
}

function validateTokenParameters(string $tokenName, string $tokenSymbol, string $totalSupply): void {
    if (strlen($tokenName) < 1 || strlen($tokenName) > 50) {
        throw new Exception('Token name must be 1-50 characters');
    }
    if (!preg_match('/^[a-zA-Z0-9\s\-_]+$/', $tokenName)) {
        throw new Exception('Token name contains invalid characters');
    }
    if (strlen($tokenSymbol) < 1 || strlen($tokenSymbol) > 10) {
        throw new Exception('Token symbol must be 1-10 characters');
    }
    if (!preg_match('/^[A-Z0-9]+$/', $tokenSymbol)) {
        throw new Exception('Token symbol must be uppercase letters and numbers only');
    }
    if (!preg_match('/^[1-9][0-9]{0,14}$/', $totalSupply)) {
        throw new Exception('Total supply must be a whole number between 1 and 999,999,999,999,999');
    }
}

function validateWalletAddress(string $address, string $chainType): void {
    if ($chainType === 'SOLANA') {
        if (!preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address)) {
            throw new Exception('Invalid Solana wallet address');
        }
    } elseif (!preg_match('/^0x[a-fA-F0-9]{40}$/', $address)) {
        throw new Exception('Invalid EVM wallet address');
    }
}

/** Solana decimals from the request: a single digit 0-9 (required). */
function solanaDecimals(array $data): int {
    $raw = trim((string) ($data['decimals'] ?? ''));
    if (!preg_match('/^[0-9]$/', $raw)) {
        throw new Exception('Decimals must be a whole number from 0 to 9');
    }
    return (int) $raw;
}

/**
 * Validated Solana token options (craft/includes/solana.php, solana-templates.json):
 * every option the template offers is checked here, before any fee is quoted.
 */
function validateSolanaParameters(array $data, string $templateId, string $totalSupply): array {
    try {
        return cc_sol_token_config($templateId, $data, $totalSupply, solanaDecimals($data));
    } catch (InvalidArgumentException $e) {
        throw new Exception($e->getMessage());
    }
}

function buildFormOptions(array $data, string $chainType, ?array $solConfig = null): array {
    $options = [
        'total_supply' => $data['total_supply'],
        'decimals' => $chainType === 'SOLANA' ? solanaDecimals($data) : intval($data['decimals'] ?? 18),
    ];
    if ($solConfig !== null) {
        // Only the validated, canonical Solana fields (base58 and URIs stay byte-exact).
        $options += $solConfig['fields'];
        if (isset($data['donation_percent']) && is_scalar($data['donation_percent']) && $data['donation_percent'] !== '') {
            $options['donation_percent'] = InputSanitizer::sanitizeString((string) $data['donation_percent']);
        }
        return $options;
    }
    $contractFields = [
        'reflection_tax', 'marketing_tax', 'liquidity_tax', 'burn_tax', 'dividend_tax',
        'buyback_tax', 'governance_tax', 'yield_tax', 'transfer_fee',
        'marketing_wallet', 'liquidity_wallet', 'development_wallet', 'founder_wallet',
        'tax_wallet', 'reserve_wallet', 'treasury_wallet', 'staking_wallet',
        'donation_percent'
    ];
    foreach ($contractFields as $field) {
        if (isset($data[$field]) && $data[$field] !== '' && is_scalar($data[$field])) {
            $options[$field] = InputSanitizer::sanitizeString((string) $data[$field]);
        }
    }
    return $options;
}

function checkRateLimit(PDO $pdo, string $userWallet): void {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS count FROM deployments
        WHERE user_wallet = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
    ");
    $stmt->execute([$userWallet]);
    if ((int) $stmt->fetch()['count'] >= 10) {
        throw new Exception('Rate limit exceeded. Maximum 10 deployments per hour.');
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) AS count FROM deployments WHERE user_wallet = ? AND status = 'PENDING'");
    $stmt->execute([$userWallet]);
    if ((int) $stmt->fetch()['count'] >= 3) {
        throw new Exception('Too many pending deployments. Please wait for current deployments to complete.');
    }
}

function logDeploymentEvent(PDO $pdo, int $deploymentId, string $event, string $message): void {
    try {
        $pdo->prepare('INSERT INTO deployment_logs (deployment_id, event_type, message, created_at) VALUES (?, ?, ?, NOW())')
            ->execute([$deploymentId, $event, $message]);
    } catch (Throwable $e) {
        error_log('Failed to log deployment event: ' . $e->getMessage());
    }
}
