<?php
chdir(__DIR__); // Ensure relative paths resolve correctly when run from cron
// update-gas-prices.php (Version 1.3) - Updates gas prices and native token prices in the database
// Uses Infura API (via secure_settings) for EVM gas prices and CoinGecko API for native token prices
// Improved error handling and logging for cron job stability
// Added timeout and fallback logic to prevent failures

require_once __DIR__ . '/../includes/bootstrap.php';

// Set JSON response headers (no-op under CLI cron)
header('Content-Type: application/json');

// Fetch Infura API key from secure_settings
try {
    $stmt = $pdo->prepare("SELECT setting_value FROM secure_settings WHERE setting_key = 'infura_api_key'");
    $stmt->execute();
    $result = $stmt->fetch();
    $INFURA_API_KEY = $result ? $result['setting_value'] : '';
    if (empty($INFURA_API_KEY)) {
        throw new Exception('Infura API key not found in secure_settings');
    }
} catch (Exception $e) {
    error_log("Failed to fetch Infura API key: " . $e->getMessage(), 3, '../storage/logs/error.log');
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Infura API key not found']);
    exit;
}

// Map chain IDs to CoinGecko coin IDs and Infura network IDs
$chainConfig = [
    'ETH' => ['coingecko_id' => 'ethereum', 'infura_network' => '1'],
    'BNB' => ['coingecko_id' => 'binancecoin', 'infura_network' => '56'],
    'POLY' => ['coingecko_id' => 'polygon-ecosystem-token', 'infura_network' => '137'],
    'BASE' => ['coingecko_id' => 'ethereum', 'infura_network' => '8453'],
    'AVAX' => ['coingecko_id' => 'avalanche-2', 'infura_network' => '43114'],
    'SOL' => ['coingecko_id' => 'solana', 'infura_network' => null]
];

// Fetch gas prices and native token prices
try {
    $stmt = $pdo->prepare("SELECT id, chain_type FROM chains WHERE status = 'ACTIVE'");
    $stmt->execute();
    $chains = $stmt->fetchAll();
    $updatedChains = [];

    foreach ($chains as $chain) {
        $chainId = $chain['id'];
        $chainType = $chain['chain_type'];
        $gasPriceWei = 0;
        $nativeTokenPriceUSD = 0;

        // Fetch gas price for EVM chains or use fixed fee for Solana
        if (strtoupper($chainType) === 'SOLANA') {
            // Solana: Fixed fee (~0.000005 SOL = 5000 lamports)
            $gasPriceWei = 5000;
        } else {
            // EVM: Use Infura Gas API with fallback
            if (isset($chainConfig[$chainId]['infura_network'])) {
                $url = "https://gas.api.infura.io/networks/{$chainConfig[$chainId]['infura_network']}/suggestedGasFees";
                $context = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'header' => "Authorization: Basic " . base64_encode($INFURA_API_KEY . ':'),
                        'timeout' => 10
                    ]
                ]);
                $response = @file_get_contents($url, false, $context);
                
                if ($response === false) {
                    error_log("Infura API call failed for chain $chainId: " . error_get_last()['message'], 3, '../storage/logs/error.log');
                    // Fallback: Fetch last known gas price from database
                    $stmt = $pdo->prepare("SELECT gas_price_wei FROM gas_prices WHERE chain_id = ? ORDER BY updated_at DESC LIMIT 1");
                    $stmt->execute([$chainId]);
                    $lastGasPrice = $stmt->fetch();
                    $gasPriceWei = $lastGasPrice ? floatval($lastGasPrice['gas_price_wei']) : 20 * 1e9; // Default to 20 Gwei
                } else {
                    $data = json_decode($response, true);
                    if (isset($data['medium']['suggestedMaxFeePerGas'])) {
                        $gasPriceWei = floatval($data['medium']['suggestedMaxFeePerGas']) * 1e9; // Gwei to Wei
                    } else {
                        error_log("Invalid Infura API response for chain $chainId", 3, '../storage/logs/error.log');
                        $stmt = $pdo->prepare("SELECT gas_price_wei FROM gas_prices WHERE chain_id = ? ORDER BY updated_at DESC LIMIT 1");
                        $stmt->execute([$chainId]);
                        $lastGasPrice = $stmt->fetch();
                        $gasPriceWei = $lastGasPrice ? floatval($lastGasPrice['gas_price_wei']) : 20 * 1e9; // Default to 20 Gwei
                    }
                }
            }
        }

        // Fetch native token price from CoinGecko
        if (isset($chainConfig[$chainId]['coingecko_id'])) {
            $coinId = $chainConfig[$chainId]['coingecko_id'];
            $url = "https://api.coingecko.com/api/v3/simple/price?ids={$coinId}&vs_currencies=usd";
            $context = stream_context_create([
                'http' => [
                    'timeout' => 10
                ]
            ]);
            $response = @file_get_contents($url, false, $context);
            
            if ($response === false) {
                error_log("CoinGecko API call failed for chain $chainId: " . error_get_last()['message'], 3, '../storage/logs/error.log');
                // Fallback: Fetch last known price from database
                $stmt = $pdo->prepare("SELECT native_token_price_usd FROM gas_prices WHERE chain_id = ? ORDER BY updated_at DESC LIMIT 1");
                $stmt->execute([$chainId]);
                $lastPrice = $stmt->fetch();
                $nativeTokenPriceUSD = $lastPrice ? floatval($lastPrice['native_token_price_usd']) : 0; // No guessed prices: deploy-token.php refuses to quote with a zero/stale price
            } else {
                $data = json_decode($response, true);
                if (isset($data[$coinId]['usd'])) {
                    $nativeTokenPriceUSD = floatval($data[$coinId]['usd']);
                } else {
                    error_log("Invalid CoinGecko API response for chain $chainId", 3, '../storage/logs/error.log');
                    $stmt = $pdo->prepare("SELECT native_token_price_usd FROM gas_prices WHERE chain_id = ? ORDER BY updated_at DESC LIMIT 1");
                    $stmt->execute([$chainId]);
                    $lastPrice = $stmt->fetch();
                    $nativeTokenPriceUSD = $lastPrice ? floatval($lastPrice['native_token_price_usd']) : 0; // No guessed prices: deploy-token.php refuses to quote with a zero/stale price
                }
            }
        }

        // Update or insert into gas_prices table
        if ($gasPriceWei > 0 || $nativeTokenPriceUSD > 0) {
            $stmt = $pdo->prepare("
                INSERT INTO gas_prices (chain_id, gas_price_wei, native_token_price_usd, updated_at)
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    gas_price_wei = VALUES(gas_price_wei),
                    native_token_price_usd = VALUES(native_token_price_usd),
                    updated_at = NOW()
            ");
            $stmt->execute([$chainId, $gasPriceWei, $nativeTokenPriceUSD]);
            $updatedChains[] = $chainId;
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Gas prices updated for chains: ' . implode(', ', $updatedChains)
    ]);

} catch (Exception $e) {
    error_log("Gas price update failed: " . $e->getMessage(), 3, '../storage/logs/error.log');
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to update gas prices: ' . $e->getMessage()
    ]);
}
?>