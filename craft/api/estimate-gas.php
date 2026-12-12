<?php
/**
 * estimate-gas.php (Version 2.1) - Gas Cost Estimation API
 * This version is now self-sufficient and resilient to a missing coingecko_id column.
 * It fetches token prices from the CoinGecko API if the data in the local database
 * is stale (older than 30 minutes) or does not exist, and then caches the new price.
 */

define('ABSPATH', dirname(__DIR__, 2) . '/');

require_once '../config.php';
require_once '../classes/CSRFProtection.php';
require_once '../classes/InputSanitizer.php';
require_once '../classes/SecurityManager.php';

// --- Helper function to call CoinGecko API ---
function get_price_from_coingecko($coin_id) {
    if (!$coin_id) {
        return null;
    }
    $url = "https://api.coingecko.com/api/v3/simple/price?ids={$coin_id}&vs_currencies=usd";
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    // Add a user-agent to avoid potential blocks
    curl_setopt($ch, CURLOPT_USERAGENT, 'CoinCrafterPro/1.0');
    $response = curl_exec($ch);
    curl_close($ch);

    if ($response) {
        $data = json_decode($response, true);
        if (isset($data[$coin_id]['usd'])) {
            return floatval($data[$coin_id]['usd']);
        }
    }
    return null;
}

// *** START FIX ***
// --- Helper function to map native token to CoinGecko ID ---
function get_coingecko_id_from_token($native_token) {
    $tokenMap = [
        'ETH' => 'ethereum',
        'BNB' => 'binancecoin',
        'POL' => 'polygon-ecosystem-token',
        'MATIC' => 'polygon-ecosystem-token', // legacy symbol for the same coin (MATIC -> POL migration)
        'AVAX' => 'avalanche-2',
        'SOL' => 'solana'
        // Add other mappings here as needed
    ];

    $upper_token = strtoupper($native_token);
    return $tokenMap[$upper_token] ?? null;
}
// *** END FIX ***


// Set JSON response headers
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: ' . ($_SERVER['HTTP_ORIGIN'] ?? '*'));
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
header('Access-Control-Allow-Credentials: true');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON data', 400);
    }

    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $data['csrf_token'] ?? '';
    if (!CSRFProtection::validateToken($csrfToken)) {
        throw new Exception('Invalid CSRF token', 403);
    }

    $chainId = InputSanitizer::sanitizeString($data['chain_id'] ?? '');
    $tierId = InputSanitizer::sanitizeString($data['tier_id'] ?? '');
    $templateId = InputSanitizer::sanitizeString($data['template_id'] ?? '');

    if (empty($chainId) || empty($tierId) || empty($templateId)) {
        throw new Exception('chain_id, tier_id, and template_id are required', 400);
    }

    // Fetch chain info
    $stmt = $pdo->prepare("SELECT native_token, chain_type, is_testnet FROM chains WHERE id = ?");
    $stmt->execute([$chainId]);
    $chainInfo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$chainInfo) {
        throw new Exception("Chain info not found for ID: $chainId", 404);
    }
    $nativeToken = $chainInfo['native_token'];
    // Solana rows store gas_estimate as total lamports (rent-exempt accounts + tx fees).
    $isSolana = strtoupper((string) $chainInfo['chain_type']) === 'SOLANA';
    // Testnets and devnets: no platform fee, and gas is paid in free test coins.
    $isTestnet = (bool) $chainInfo['is_testnet'];

    $stmt = $pdo->prepare("SELECT gas_price_wei, native_token_price_usd, updated_at FROM gas_prices WHERE chain_id = ?");
    $stmt->execute([$chainId]);
    $gasPriceData = $stmt->fetch(PDO::FETCH_ASSOC);

    // Testnet coins have no real price: skip CoinGecko and report $0.
    $nativeTokenPriceUSD = 0.0;
    if (!$isTestnet) {
        $coingeckoId = get_coingecko_id_from_token($nativeToken);
        if (!$coingeckoId) {
            throw new Exception("CoinGecko ID could not be determined for native token: $nativeToken", 500);
        }

        $priceIsStale = !$gasPriceData
            || floatval($gasPriceData['native_token_price_usd']) <= 0
            || (time() - strtotime($gasPriceData['updated_at'])) > 1800; // 30 minutes

        if ($priceIsStale) {
            $newPrice = get_price_from_coingecko($coingeckoId);
            if ($newPrice !== null) {
                $nativeTokenPriceUSD = $newPrice;
                // Use existing gas price or a default if none is set
                $gasPriceWei = $gasPriceData['gas_price_wei'] ?? 20000000000; // Default 20 Gwei

                $upsertStmt = $pdo->prepare(
                    "INSERT INTO gas_prices (chain_id, gas_price_wei, native_token_price_usd, updated_at)
                     VALUES (?, ?, ?, NOW()) AS new_gp
                     ON DUPLICATE KEY UPDATE
                     native_token_price_usd = new_gp.native_token_price_usd, updated_at = NOW()"
                );
                $upsertStmt->execute([$chainId, $gasPriceWei, $nativeTokenPriceUSD]);
            } else {
                // If API fails, use the stale price if available, otherwise fail
                if ($gasPriceData) {
                    $nativeTokenPriceUSD = floatval($gasPriceData['native_token_price_usd']);
                } else {
                    throw new Exception("Could not fetch live price and no cached price available for $chainId.", 503);
                }
            }
        } else {
            $nativeTokenPriceUSD = floatval($gasPriceData['native_token_price_usd']);
        }

        if ($nativeTokenPriceUSD <= 0) {
            throw new Exception("Native token price is zero or invalid for $chainId.", 404);
        }
    }

    // Use the fetched or default gas price
    $gasPriceWei = $gasPriceData ? $gasPriceData['gas_price_wei'] : 20000000000; // Default 20 Gwei

    $stmt = $pdo->prepare("SELECT gas_estimate FROM available_contracts WHERE chain_id = ? AND tier_id = ? AND template_id = ?");
    $stmt->execute([$chainId, $tierId, $templateId]);
    $contract = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$contract) {
        throw new Exception('Contract combination not available', 404);
    }

    $stmt = $pdo->prepare("SELECT platform_fee_usd FROM tiers WHERE id = ?");
    $stmt->execute([$tierId]);
    $tier = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tier) {
        throw new Exception('Tier not found', 404);
    }
    $platformFeeUSD = $isTestnet ? 0.0 : floatval($tier['platform_fee_usd']);

    $gasEstimate = intval($contract['gas_estimate']);
    $gasCostNative = $isSolana ? $gasEstimate / 1e9 : ($gasEstimate * $gasPriceWei) / 1e18;
    $gasCostUSD = $gasCostNative * $nativeTokenPriceUSD;

    $platformFeeNative = ($nativeTokenPriceUSD > 0) ? $platformFeeUSD / $nativeTokenPriceUSD : 0;

    $totalCostUSD = $platformFeeUSD + $gasCostUSD;
    $totalCostNative = $platformFeeNative + $gasCostNative;

    echo json_encode([
        'success' => true,
        // *** START FIX ***
        // The original estimate logic had a small error, returning only gas_cost_usd
        // This provides more complete information to the frontend.
        'gas_estimate' => number_format($gasEstimate),
        'gas_cost_usd' => number_format($gasCostUSD, 2),
        'gas_cost_native' => number_format($gasCostNative, 6),
        'platform_fee_usd' => number_format($platformFeeUSD, 2),
        'total_cost_usd' => number_format($totalCostUSD, 2),
        'native_token' => $nativeToken,
        'unit' => $isSolana ? 'lamports' : 'gas',
        'is_testnet' => $isTestnet,
        'cost_label' => $isTestnet ? 'Free (testnet): gas is paid in free test ' . $nativeToken : null
        // *** END FIX ***
    ]);

} catch (Exception $e) {
    // Ensure error code is properly set for HTTP response
    $errorCode = $e->getCode() > 0 ? $e->getCode() : 500;
    http_response_code($errorCode);

    // Log the error for debugging
    error_log("Gas Estimation API Error: " . $e->getMessage());

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_code' => 'GAS_ESTIMATION_ERROR'
    ]);
}