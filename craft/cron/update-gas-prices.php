<?php
chdir(__DIR__); // Ensure relative paths resolve correctly when run from cron
// update-gas-prices.php (Version 2.0) - Updates gas prices and native token prices in the database.
// EVM gas price: eth_gasPrice from each active chain's RPC (cc_chain_rpc_url: public endpoint,
// or the Admin Infura key server-side when set). Native token prices: CoinGecko, mainnets only
// (testnet coins have no price). No Infura key is required.

require_once __DIR__ . '/../includes/bootstrap.php';

// Set JSON response headers (no-op under CLI cron)
header('Content-Type: application/json');

const CC_CRON_LOG = '../storage/logs/error.log';

/** Native token symbol => CoinGecko coin id. MATIC is the legacy symbol for POL. */
$coinGeckoIds = [
    'ETH'   => 'ethereum',
    'BNB'   => 'binancecoin',
    'POL'   => 'polygon-ecosystem-token',
    'MATIC' => 'polygon-ecosystem-token',
    'AVAX'  => 'avalanche-2',
    'SOL'   => 'solana',
];

function cc_cron_log(string $message): void {
    error_log(date('c') . " update-gas-prices: $message\n", 3, CC_CRON_LOG);
}

/** Last stored gas_prices row for a chain, or null. */
function cc_last_gas_row(PDO $pdo, string $chainId): ?array {
    $stmt = $pdo->prepare('SELECT gas_price_wei, native_token_price_usd FROM gas_prices WHERE chain_id = ?');
    $stmt->execute([$chainId]);
    return $stmt->fetch() ?: null;
}

try {
    $chains = $pdo->query("SELECT id, rpc_url, native_token, chain_type, is_testnet FROM chains WHERE status = 'ACTIVE'")->fetchAll();

    // One CoinGecko request for every mainnet coin.
    $wantedIds = [];
    foreach ($chains as $chain) {
        $coinId = $coinGeckoIds[strtoupper((string) $chain['native_token'])] ?? null;
        if (!$chain['is_testnet'] && $coinId) {
            $wantedIds[$coinId] = true;
        }
    }
    $prices = [];
    if ($wantedIds) {
        $url = 'https://api.coingecko.com/api/v3/simple/price?ids=' . implode(',', array_keys($wantedIds)) . '&vs_currencies=usd';
        $response = @file_get_contents($url, false, stream_context_create(['http' => [
            'timeout' => 10,
            'header' => "User-Agent: CoinCrafterPro/1.0\r\n",
        ]]));
        $decoded = $response === false ? null : json_decode($response, true);
        if (is_array($decoded)) {
            $prices = $decoded;
        } else {
            cc_cron_log('CoinGecko request failed; keeping last known prices');
        }
    }

    $upsert = $pdo->prepare("
        INSERT INTO gas_prices (chain_id, gas_price_wei, native_token_price_usd, updated_at)
        VALUES (?, ?, ?, NOW()) AS new_row
        ON DUPLICATE KEY UPDATE
            gas_price_wei = new_row.gas_price_wei,
            native_token_price_usd = new_row.native_token_price_usd,
            updated_at = NOW()
    ");

    $updatedChains = [];
    foreach ($chains as $chain) {
        $chainId = $chain['id'];
        $last = cc_last_gas_row($pdo, $chainId);

        // Gas price
        if (strtoupper((string) $chain['chain_type']) === 'SOLANA') {
            $gasPriceWei = '5000'; // lamports per signature
        } else {
            try {
                $gasPriceWei = cc_hex_to_dec((string) cc_json_rpc(cc_chain_rpc_url($pdo, $chain), 'eth_gasPrice', []));
            } catch (Throwable $e) {
                cc_cron_log("eth_gasPrice failed for $chainId: " . $e->getMessage());
                $gasPriceWei = '0';
            }
            if ($gasPriceWei === '0') {
                $gasPriceWei = $last ? (string) $last['gas_price_wei'] : '20000000000'; // 20 Gwei
            }
        }

        // Native token price (mainnets only; never guessed)
        $coinId = $coinGeckoIds[strtoupper((string) $chain['native_token'])] ?? null;
        $price = (!$chain['is_testnet'] && $coinId) ? (float) ($prices[$coinId]['usd'] ?? 0) : 0.0;
        if ($price > 0 || $chain['is_testnet']) {
            $upsert->execute([$chainId, $gasPriceWei, $price > 0 ? $price : (float) ($last['native_token_price_usd'] ?? 0)]);
        } elseif ($last) {
            // No live price: refresh gas only and keep updated_at, so deploy-token.php
            // still treats the old price as stale instead of quoting a fee with it.
            $pdo->prepare('UPDATE gas_prices SET gas_price_wei = ?, updated_at = updated_at WHERE chain_id = ?')
                ->execute([$gasPriceWei, $chainId]);
        } else {
            cc_cron_log("No price for $chainId and no stored row; skipped");
            continue;
        }
        $updatedChains[] = $chainId;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Gas prices updated for chains: ' . implode(', ', $updatedChains)
    ]);

} catch (Throwable $e) {
    cc_cron_log('Gas price update failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to update gas prices: ' . $e->getMessage()
    ]);
}
