<?php
// /craft/admin/validate-wallets.php
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';
require_once '../classes/SecurityManager.php';

session_start();

// Check admin authentication
if (!isset($_SESSION['admin_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit;
}

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// Set JSON header
header('Content-Type: application/json');

// Wallet validation functions
function validateEVMAddress($address) {
    return preg_match('/^0x[a-fA-F0-9]{40}$/', trim($address));
}

function validateSolanaAddress($address) {
    return preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', trim($address));
}

function formatWalletDisplay($address) {
    if (strlen($address) > 20) {
        return substr($address, 0, 10) . '...' . substr($address, -8);
    }
    return $address;
}

try {
    // Database connection
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // Load wallet settings from database
    $security = new SecurityManager();
    $walletSettings = [];
    
    $walletKeys = ['fees_wallet_evm', 'donation_wallet_evm', 'fees_wallet_solana', 'donation_wallet_solana'];
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM secure_settings WHERE setting_key IN ('" . implode("','", $walletKeys) . "')");
    $stmt->execute();
    
    while ($row = $stmt->fetch()) {
        try {
            $decryptedValue = $security->decryptData($row['setting_value']);
            $walletSettings[$row['setting_key']] = trim($decryptedValue);
        } catch (Exception $e) {
            // If decryption fails, consider it empty
            $walletSettings[$row['setting_key']] = '';
        }
    }

    // Validate each wallet type
    $results = [];
    $overallValid = true;
    $configuredCount = 0;

    // EVM Fees Wallet
    $evmFees = $walletSettings['fees_wallet_evm'] ?? '';
    if (empty($evmFees)) {
        $results['fees_wallet_evm'] = [
            'status' => 'not_configured',
            'message' => 'Not configured',
            'address' => '',
            'icon' => 'exclamation-triangle',
            'class' => 'warning'
        ];
    } elseif (validateEVMAddress($evmFees)) {
        $results['fees_wallet_evm'] = [
            'status' => 'valid',
            'message' => 'Valid EVM address',
            'address' => formatWalletDisplay($evmFees),
            'icon' => 'check-circle',
            'class' => 'success'
        ];
        $configuredCount++;
    } else {
        $results['fees_wallet_evm'] = [
            'status' => 'invalid',
            'message' => 'Invalid EVM address format',
            'address' => formatWalletDisplay($evmFees),
            'icon' => 'times-circle',
            'class' => 'danger'
        ];
        $overallValid = false;
    }

    // EVM Donation Wallet
    $evmDonation = $walletSettings['donation_wallet_evm'] ?? '';
    if (empty($evmDonation)) {
        $results['donation_wallet_evm'] = [
            'status' => 'not_configured',
            'message' => 'Not configured',
            'address' => '',
            'icon' => 'exclamation-triangle',
            'class' => 'warning'
        ];
    } elseif (validateEVMAddress($evmDonation)) {
        $results['donation_wallet_evm'] = [
            'status' => 'valid',
            'message' => 'Valid EVM address',
            'address' => formatWalletDisplay($evmDonation),
            'icon' => 'check-circle',
            'class' => 'success'
        ];
        $configuredCount++;
    } else {
        $results['donation_wallet_evm'] = [
            'status' => 'invalid',
            'message' => 'Invalid EVM address format',
            'address' => formatWalletDisplay($evmDonation),
            'icon' => 'times-circle',
            'class' => 'danger'
        ];
        $overallValid = false;
    }

    // Solana Fees Wallet
    $solanaFees = $walletSettings['fees_wallet_solana'] ?? '';
    if (empty($solanaFees)) {
        $results['fees_wallet_solana'] = [
            'status' => 'not_configured',
            'message' => 'Not configured',
            'address' => '',
            'icon' => 'exclamation-triangle',
            'class' => 'warning'
        ];
    } elseif (validateSolanaAddress($solanaFees)) {
        $results['fees_wallet_solana'] = [
            'status' => 'valid',
            'message' => 'Valid Solana address',
            'address' => formatWalletDisplay($solanaFees),
            'icon' => 'check-circle',
            'class' => 'success'
        ];
        $configuredCount++;
    } else {
        $results['fees_wallet_solana'] = [
            'status' => 'invalid',
            'message' => 'Invalid Solana address format',
            'address' => formatWalletDisplay($solanaFees),
            'icon' => 'times-circle',
            'class' => 'danger'
        ];
        $overallValid = false;
    }

    // Solana Donation Wallet
    $solanaDonation = $walletSettings['donation_wallet_solana'] ?? '';
    if (empty($solanaDonation)) {
        $results['donation_wallet_solana'] = [
            'status' => 'not_configured',
            'message' => 'Not configured',
            'address' => '',
            'icon' => 'exclamation-triangle',
            'class' => 'warning'
        ];
    } elseif (validateSolanaAddress($solanaDonation)) {
        $results['donation_wallet_solana'] = [
            'status' => 'valid',
            'message' => 'Valid Solana address',
            'address' => formatWalletDisplay($solanaDonation),
            'icon' => 'check-circle',
            'class' => 'success'
        ];
        $configuredCount++;
    } else {
        $results['donation_wallet_solana'] = [
            'status' => 'invalid',
            'message' => 'Invalid Solana address format',
            'address' => formatWalletDisplay($solanaDonation),
            'icon' => 'times-circle',
            'class' => 'danger'
        ];
        $overallValid = false;
    }

    // Generate summary
    $totalWallets = 4;
    $validCount = 0;
    $invalidCount = 0;
    $notConfiguredCount = 0;

    foreach ($results as $result) {
        switch ($result['status']) {
            case 'valid':
                $validCount++;
                break;
            case 'invalid':
                $invalidCount++;
                break;
            case 'not_configured':
                $notConfiguredCount++;
                break;
        }
    }

    // Determine overall status
    $overallStatus = 'success';
    $overallMessage = "All configured wallets are valid! ({$validCount}/{$totalWallets} configured)";
    
    if ($invalidCount > 0) {
        $overallStatus = 'danger';
        $overallMessage = "Found {$invalidCount} invalid wallet address(es). Please check and correct.";
    } elseif ($configuredCount === 0) {
        $overallStatus = 'warning';
        $overallMessage = "No wallet addresses are configured. Please add at least one wallet.";
    } elseif ($configuredCount < $totalWallets) {
        $overallStatus = 'info';
        $overallMessage = "Validation successful! {$configuredCount}/{$totalWallets} wallets configured.";
    }

    // Return results
    echo json_encode([
        'success' => true,
        'overall_status' => $overallStatus,
        'overall_message' => $overallMessage,
        'summary' => [
            'total' => $totalWallets,
            'valid' => $validCount,
            'invalid' => $invalidCount,
            'not_configured' => $notConfiguredCount
        ],
        'wallets' => [
            'EVM Fees Wallet' => $results['fees_wallet_evm'],
            'EVM Donation Wallet' => $results['donation_wallet_evm'],
            'Solana Fees Wallet' => $results['fees_wallet_solana'],
            'Solana Donation Wallet' => $results['donation_wallet_solana']
        ],
        'recommendations' => [
            'Configure at least one fees wallet for platform revenue',
            'Donation wallets are optional but recommended',
            'EVM wallets work for BASE, ETH, BNB, POLY, AVAX chains',
            'Solana wallets only work for SOL token deployments',
            'Double-check addresses before deploying to mainnet'
        ]
    ]);

} catch (PDOException $e) {
    error_log("Database error in wallet validation: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Database error while loading wallet settings'
    ]);
    
} catch (Exception $e) {
    error_log("General error in wallet validation: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Unexpected error occurred during wallet validation'
    ]);
}
?>