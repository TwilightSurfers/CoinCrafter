<?php
// /craft/admin/settings.php
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';
require_once '../classes/SecurityManager.php';
require_once '../classes/CSRFProtection.php';
require_once '../classes/InputSanitizer.php';

session_start();

if (!isset($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = new PDO(
    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$errors = [];
$success = '';
$security = new SecurityManager();

// Wallet validation functions
function validateEVMAddress($address) {
    return preg_match('/^0x[a-fA-F0-9]{40}$/', trim($address));
}

function validateSolanaAddress($address) {
    return preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', trim($address));
}

function sanitizeEVMAddress($input) {
    $cleaned = trim($input);
    if (validateEVMAddress($cleaned)) {
        return $cleaned;
    }
    return '';
}

function sanitizeSolanaAddress($input) {
    $cleaned = trim($input);
    if (validateSolanaAddress($cleaned)) {
        return $cleaned;
    }
    return '';
}

// Load existing settings
$currentSettings = [];
$stmt = $pdo->prepare("SELECT setting_key, setting_value FROM secure_settings");
$stmt->execute();
while ($row = $stmt->fetch()) {
    try {
        $currentSettings[$row['setting_key']] = $security->decryptData($row['setting_value']);
    } catch (Exception $e) {
        $currentSettings[$row['setting_key']] = '[Decryption Error]';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && CSRFProtection::validateToken($_POST['csrf_token'] ?? '')) {
    // Validate wallet addresses before processing
    $walletErrors = [];

    if (!empty($_POST['fees_wallet_evm']) && !validateEVMAddress($_POST['fees_wallet_evm'])) {
        $walletErrors[] = 'EVM Fees Wallet address is invalid. Must be a valid 0x... address.';
    }

    if (!empty($_POST['donation_wallet_evm']) && !validateEVMAddress($_POST['donation_wallet_evm'])) {
        $walletErrors[] = 'EVM Donation Wallet address is invalid. Must be a valid 0x... address.';
    }

    if (!empty($_POST['fees_wallet_solana']) && !validateSolanaAddress($_POST['fees_wallet_solana'])) {
        $walletErrors[] = 'Solana Fees Wallet address is invalid. Must be a valid base58 address.';
    }

    if (!empty($_POST['donation_wallet_solana']) && !validateSolanaAddress($_POST['donation_wallet_solana'])) {
        $walletErrors[] = 'Solana Donation Wallet address is invalid. Must be a valid base58 address.';
    }

    if (!empty($walletErrors)) {
        $errors = array_merge($errors, $walletErrors);
    } else {
        $apiKeys = [
            'coingecko_api_key' => InputSanitizer::sanitizeString($_POST['coingecko_api_key'] ?? ''),
            'infura_api_key' => InputSanitizer::sanitizeString($_POST['infura_api_key'] ?? ''),
            'solana_rpc_key' => InputSanitizer::sanitizeString($_POST['solana_rpc_key'] ?? ''),
            'smtp_host' => InputSanitizer::sanitizeString($_POST['smtp_host'] ?? ''),
            'smtp_username' => InputSanitizer::sanitizeString($_POST['smtp_username'] ?? ''),
            'smtp_password' => InputSanitizer::sanitizeString($_POST['smtp_password'] ?? ''),
            'smtp_port' => InputSanitizer::sanitizeNumeric($_POST['smtp_port'] ?? '', false),
            'fees_wallet_evm' => sanitizeEVMAddress($_POST['fees_wallet_evm'] ?? ''),
            'fees_wallet_evm_label' => InputSanitizer::sanitizeString($_POST['fees_wallet_evm_label'] ?? ''),
            'donation_wallet_evm' => sanitizeEVMAddress($_POST['donation_wallet_evm'] ?? ''),
            'donation_wallet_evm_label' => InputSanitizer::sanitizeString($_POST['donation_wallet_evm_label'] ?? ''),
            'fees_wallet_solana' => sanitizeSolanaAddress($_POST['fees_wallet_solana'] ?? ''),
            'fees_wallet_solana_label' => InputSanitizer::sanitizeString($_POST['fees_wallet_solana_label'] ?? ''),
            'donation_wallet_solana' => sanitizeSolanaAddress($_POST['donation_wallet_solana'] ?? ''),
            'donation_wallet_solana_label' => InputSanitizer::sanitizeString($_POST['donation_wallet_solana_label'] ?? ''),
            'admin_email' => InputSanitizer::sanitizeEmail($_POST['admin_email'] ?? ''),
            'app_debug' => $_POST['app_debug'] ?? 'false'
        ];

        $stmt = $pdo->prepare("
            INSERT INTO secure_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
        ");

        $updatedCount = 0;
        foreach ($apiKeys as $key => $value) {
            if ($value !== '' || $key === 'app_debug') { // Allow empty debug setting
                $encryptedValue = $security->encryptData($value);
                $stmt->execute([$key, $encryptedValue, $encryptedValue]);
                $updatedCount++;
            }
        }

        if ($updatedCount > 0) {
            $success = "Settings updated successfully. ({$updatedCount} settings saved)";
            // Write debug flag to a plain file so config.php can read it without a DB connection
            $debugFlagFile = ABSPATH . 'storage/app_debug';
            file_put_contents($debugFlagFile, ($apiKeys['app_debug'] === 'true') ? 'true' : 'false');
            // Reload settings to show updated values
            $currentSettings = [];
            $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM secure_settings");
            $stmt->execute();
            while ($row = $stmt->fetch()) {
                try {
                    $currentSettings[$row['setting_key']] = $security->decryptData($row['setting_value']);
                } catch (Exception $e) {
                    $currentSettings[$row['setting_key']] = '[Decryption Error]';
                }
            }
        } else {
            $errors[] = 'No settings were updated. Please fill in at least one field.';
        }
    }
}

// Check system status
$systemStatus = [
    'database' => 'Connected',
    'encryption' => 'Working',
    'smtp' => isset($currentSettings['smtp_host']) && !empty($currentSettings['smtp_host']) ? 'Configured' : 'Not Configured',
    'apis' => (isset($currentSettings['coingecko_api_key']) && !empty($currentSettings['coingecko_api_key'])) ? 'Configured' : 'Partial',
    'wallets' => (isset($currentSettings['fees_wallet_evm']) || isset($currentSettings['fees_wallet_solana'])) ? 'Configured' : 'Not Configured'
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - Coin Crafter Pro</title>
    <link rel="icon" type="image/svg+xml" href="../assets/images/favicon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css" integrity="sha384-nRgPTkuX86pH8yjPJUAFuASXQSSl2/bBUiNV47vSYpKFxHJhbcrGnmlYpYJMeD7a" crossorigin="anonymous">
    <link href="../assets/css/admin.css" rel="stylesheet">
</head>
<body>
    <?php include 'templates/header.php'; ?>
    <div class="container-fluid mt-4">
        <div class="row">
            <div class="col-12">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h1><i class="fas fa-cog"></i> System Settings</h1>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#statusModal">
                            <i class="fas fa-info-circle"></i> System Status
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="window.location.reload()">
                            <i class="fas fa-sync-alt"></i> Refresh
                        </button>
                    </div>
                </div>

                <?php if ($errors): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="fas fa-exclamation-triangle"></i> <strong>Error:</strong>
                        <ul class="mb-0">
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo htmlspecialchars($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <form method="POST" class="needs-validation" novalidate>
                    <div class="row">
                        <!-- API Configuration -->
                        <div class="col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0"><i class="fas fa-key me-1"></i> API Configuration</h5>
                                    <small>External service API keys for price feeds and blockchain access</small>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="coingecko_api_key" class="form-label">
                                            <i class="fas fa-chart-line"></i> CoinGecko API Key
                                            <span class="badge bg-secondary ms-1">Price Feeds</span>
                                        </label>
                                        <input type="password" class="form-control" id="coingecko_api_key" name="coingecko_api_key"
                                               value="<?php echo htmlspecialchars($currentSettings['coingecko_api_key'] ?? ''); ?>"
                                               placeholder="Enter CoinGecko API key">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Used for real-time cryptocurrency price data</small>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="infura_api_key" class="form-label">
                                            <i class="fab fa-ethereum"></i> Infura API Key
                                            <span class="badge bg-secondary ms-1">EVM Chains</span>
                                        </label>
                                        <input type="password" class="form-control" id="infura_api_key" name="infura_api_key"
                                               value="<?php echo htmlspecialchars($currentSettings['infura_api_key'] ?? ''); ?>"
                                               placeholder="Enter Infura project API key">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Required for Ethereum, Polygon deployments</small>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="solana_rpc_key" class="form-label">
                                            <i class="fas fa-sun"></i> Solana RPC Key
                                            <span class="badge bg-secondary ms-1">Solana</span>
                                        </label>
                                        <input type="password" class="form-control" id="solana_rpc_key" name="solana_rpc_key"
                                               value="<?php echo htmlspecialchars($currentSettings['solana_rpc_key'] ?? ''); ?>"
                                               placeholder="Enter Solana RPC endpoint key">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Required for Solana token deployments</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Email & Communication -->
                        <div class="col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0"><i class="fas fa-envelope me-1"></i> Email & Communication</h5>
                                    <small>SMTP settings for admin notifications and alerts</small>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="smtp_host" class="form-label">
                                            <i class="fas fa-server"></i> SMTP Host
                                        </label>
                                        <input type="text" class="form-control" id="smtp_host" name="smtp_host"
                                               value="<?php echo htmlspecialchars($currentSettings['smtp_host'] ?? ''); ?>"
                                               placeholder="e.g., smtp.gmail.com">
                                    </div>

                                    <div class="row">
                                        <div class="col-md-8 mb-3">
                                            <label for="smtp_username" class="form-label">
                                                <i class="fas fa-user"></i> SMTP Username
                                            </label>
                                            <input type="text" class="form-control" id="smtp_username" name="smtp_username"
                                                   value="<?php echo htmlspecialchars($currentSettings['smtp_username'] ?? ''); ?>"
                                                   placeholder="your-email@domain.com">
                                        </div>
                                        <div class="col-md-4 mb-3">
                                            <label for="smtp_port" class="form-label">
                                                <i class="fas fa-plug"></i> Port
                                            </label>
                                            <input type="number" class="form-control" id="smtp_port" name="smtp_port"
                                                   value="<?php echo htmlspecialchars($currentSettings['smtp_port'] ?? '587'); ?>"
                                                   placeholder="587">
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="smtp_password" class="form-label">
                                            <i class="fas fa-lock"></i> SMTP Password
                                        </label>
                                        <input type="password" class="form-control" id="smtp_password" name="smtp_password"
                                               value="<?php echo htmlspecialchars($currentSettings['smtp_password'] ?? ''); ?>"
                                               placeholder="Enter SMTP password">
                                        <div class="form-text">
                                            <small><i class="fas fa-shield-alt"></i> Stored encrypted in database</small>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="admin_email" class="form-label">
                                            <i class="fas fa-user-shield"></i> Admin Email
                                        </label>
                                        <input type="email" class="form-control" id="admin_email" name="admin_email"
                                               value="<?php echo htmlspecialchars($currentSettings['admin_email'] ?? ''); ?>"
                                               placeholder="admin@yourdomain.com">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Receives system alerts and reports</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Wallet Configuration -->
                        <div class="col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0"><i class="fas fa-wallet me-1"></i> Wallet Configuration</h5>
                                    <small>Platform wallets for receiving fees and donations</small>
                                </div>
                                <div class="card-body">
                                    <h6 class="text-muted"><i class="fab fa-ethereum me-1"></i> EVM Chains (BASE, ETH, BNB, POLY, AVAX)</h6>

                                    <div class="mb-3">
                                        <label for="fees_wallet_evm_label" class="form-label">
                                            <i class="fas fa-tag"></i> Nickname (EVM Fees Wallet)
                                        </label>
                                        <input type="text" class="form-control" id="fees_wallet_evm_label" name="fees_wallet_evm_label"
                                               value="<?php echo htmlspecialchars($currentSettings['fees_wallet_evm_label'] ?? ''); ?>"
                                               placeholder="e.g. Main Treasury" maxlength="64">
                                    </div>
                                    <div class="mb-3">
                                        <label for="fees_wallet_evm" class="form-label">
                                            <i class="fas fa-coins"></i> Platform Fees Wallet
                                        </label>
                                        <input type="text" class="form-control" id="fees_wallet_evm" name="fees_wallet_evm"
                                               value="<?php echo htmlspecialchars($currentSettings['fees_wallet_evm'] ?? ''); ?>"
                                               placeholder="0x1234567890abcdef1234567890abcdef12345678"
                                               pattern="^0x[a-fA-F0-9]{40}$">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Receives platform fees from EVM token deployments</small>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="donation_wallet_evm_label" class="form-label">
                                            <i class="fas fa-tag"></i> Nickname (EVM Donation Wallet)
                                        </label>
                                        <input type="text" class="form-control" id="donation_wallet_evm_label" name="donation_wallet_evm_label"
                                               value="<?php echo htmlspecialchars($currentSettings['donation_wallet_evm_label'] ?? ''); ?>"
                                               placeholder="e.g. Donations Cold Wallet" maxlength="64">
                                    </div>
                                    <div class="mb-3">
                                        <label for="donation_wallet_evm" class="form-label">
                                            <i class="fas fa-heart"></i> Donation Wallet
                                        </label>
                                        <input type="text" class="form-control" id="donation_wallet_evm" name="donation_wallet_evm"
                                               value="<?php echo htmlspecialchars($currentSettings['donation_wallet_evm'] ?? ''); ?>"
                                               placeholder="0x1234567890abcdef1234567890abcdef12345678"
                                               pattern="^0x[a-fA-F0-9]{40}$">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Receives optional user donations from EVM deployments</small>
                                        </div>
                                    </div>

                                    <hr>
                                    <h6 class="text-muted"><i class="fas fa-sun me-1"></i> Solana Chain</h6>

                                    <div class="mb-3">
                                        <label for="fees_wallet_solana_label" class="form-label">
                                            <i class="fas fa-tag"></i> Nickname (Solana Fees Wallet)
                                        </label>
                                        <input type="text" class="form-control" id="fees_wallet_solana_label" name="fees_wallet_solana_label"
                                               value="<?php echo htmlspecialchars($currentSettings['fees_wallet_solana_label'] ?? ''); ?>"
                                               placeholder="e.g. Solana Fee Collector" maxlength="64">
                                    </div>
                                    <div class="mb-3">
                                        <label for="fees_wallet_solana" class="form-label">
                                            <i class="fas fa-coins"></i> Platform Fees Wallet
                                        </label>
                                        <input type="text" class="form-control" id="fees_wallet_solana" name="fees_wallet_solana"
                                               value="<?php echo htmlspecialchars($currentSettings['fees_wallet_solana'] ?? ''); ?>"
                                               placeholder="11111111111111111111111111111112"
                                               pattern="^[1-9A-HJ-NP-Za-km-z]{32,44}$">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Receives platform fees from Solana token deployments</small>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="donation_wallet_solana_label" class="form-label">
                                            <i class="fas fa-tag"></i> Nickname (Solana Donation Wallet)
                                        </label>
                                        <input type="text" class="form-control" id="donation_wallet_solana_label" name="donation_wallet_solana_label"
                                               value="<?php echo htmlspecialchars($currentSettings['donation_wallet_solana_label'] ?? ''); ?>"
                                               placeholder="e.g. Solana Donations" maxlength="64">
                                    </div>
                                    <div class="mb-3">
                                        <label for="donation_wallet_solana" class="form-label">
                                            <i class="fas fa-heart"></i> Donation Wallet
                                        </label>
                                        <input type="text" class="form-control" id="donation_wallet_solana" name="donation_wallet_solana"
                                               value="<?php echo htmlspecialchars($currentSettings['donation_wallet_solana'] ?? ''); ?>"
                                               placeholder="11111111111111111111111111111112"
                                               pattern="^[1-9A-HJ-NP-Za-km-z]{32,44}$">
                                        <div class="form-text">
                                            <small><i class="fas fa-info-circle"></i> Receives optional user donations from Solana deployments</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- System Configuration -->
                        <div class="col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0"><i class="fas fa-cogs me-1"></i> System Configuration</h5>
                                    <small>Application behavior and security settings</small>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="app_debug" class="form-label">
                                            <i class="fas fa-bug"></i> Debug Mode
                                        </label>
                                        <select class="form-select" id="app_debug" name="app_debug">
                                            <option value="false" <?php echo ($currentSettings['app_debug'] ?? 'false') === 'false' ? 'selected' : ''; ?>>
                                                Disabled (Production)
                                            </option>
                                            <option value="true" <?php echo ($currentSettings['app_debug'] ?? 'false') === 'true' ? 'selected' : ''; ?>>
                                                Enabled (Development)
                                            </option>
                                        </select>
                                        <div class="form-text">
                                            <small><i class="fas fa-exclamation-triangle"></i> Only enable for troubleshooting</small>
                                        </div>
                                    </div>

                                    <div class="alert alert-primary">
                                        <i class="fas fa-lightbulb me-1"></i> <strong>Tip:</strong>
                                        All sensitive data is encrypted using Sodium before storage in the database.
                                    </div>

                                    <div class="alert alert-secondary">
                                        <i class="fas fa-shield-alt me-1"></i> <strong>Security:</strong>
                                        Wallet addresses use different validation patterns:
                                        <ul class="mb-0 mt-2">
                                            <li><strong>EVM:</strong> 40-character hex (0x...)</li>
                                            <li><strong>Solana:</strong> 32-44 character base58</li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Quick Actions -->
                        <div class="col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0"><i class="fas fa-tools me-1"></i> Quick Actions</h5>
                                    <small>Common administrative tasks</small>
                                </div>
                                <div class="card-body">
                                    <div class="d-grid gap-2">
                                        <button type="button" class="btn btn-primary" onclick="testApiConnections()">
                                            <i class="fas fa-wifi me-1"></i> Test API Connections
                                        </button>
                                        <button type="button" class="btn btn-primary" onclick="testEmailSettings()">
                                            <i class="fas fa-paper-plane me-1"></i> Send Test Email
                                        </button>
                                        <button type="button" class="btn btn-primary" onclick="validateWallets()">
                                            <i class="fas fa-wallet me-1"></i> Validate Wallet Addresses
                                        </button>
                                        <button type="button" class="btn btn-secondary" onclick="viewSystemLogs()">
                                            <i class="fas fa-file-alt me-1"></i> View System Logs
                                        </button>
                                        <button type="button" class="btn btn-danger" onclick="clearCache()">
                                            <i class="fas fa-trash me-1"></i> Clear System Cache
                                        </button>
                                    </div>

                                    <hr>

                                    <div class="small text-muted">
                                        <p><i class="fas fa-clock"></i> <strong>Last Updated:</strong><br>
                                        <?php
                                        $stmt = $pdo->prepare("SELECT MAX(updated_at) as last_update FROM secure_settings");
                                        $stmt->execute();
                                        $lastUpdate = $stmt->fetch()['last_update'];
                                        echo $lastUpdate ? date('M j, Y \a\t g:i A', strtotime($lastUpdate)) : 'Never';
                                        ?>
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center">
                                <div class="text-muted">
                                    <small><i class="fas fa-database"></i> Settings stored: <?php echo count($currentSettings); ?> items</small>
                                </div>
                                <div>
                                    <?php echo CSRFProtection::getTokenField(); ?>
                                    <button type="button" class="btn btn-secondary me-2" onclick="window.location.href='dashboard.php'">
                                        <i class="fas fa-arrow-left"></i> Back to Dashboard
                                    </button>
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-save"></i> Save Settings
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- System Status Modal -->
    <div class="modal fade" id="statusModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-heartbeat"></i> System Status</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <?php foreach ($systemStatus as $component => $status): ?>
                            <div class="col-6 mb-3">
                                <div class="d-flex align-items-center">
                                    <i class="fas fa-circle text-<?php echo $status === 'Connected' || $status === 'Working' || $status === 'Configured' ? 'success' : 'warning'; ?> me-2"></i>
                                    <div>
                                        <strong><?php echo ucfirst($component); ?></strong><br>
                                        <small class="text-muted"><?php echo $status; ?></small>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <?php include 'templates/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.min.js" integrity="sha384-89aa4glufciPv46aKltztWQEmk+Tu9W2RhzXr6VcnUUEub7F8+06RcL2RYLCOHUq" crossorigin="anonymous"></script>

    <script>
        // Form validation
        (function() {
            'use strict';
            window.addEventListener('load', function() {
                var forms = document.getElementsByClassName('needs-validation');
                var validation = Array.prototype.filter.call(forms, function(form) {
                    form.addEventListener('submit', function(event) {
                        if (form.checkValidity() === false) {
                            event.preventDefault();
                            event.stopPropagation();
                        }
                        form.classList.add('was-validated');
                    }, false);
                });
            }, false);
        })();

        // Quick action functions (placeholders for now)
        function testApiConnections() {
            alert('API connection testing - Coming soon!');
        }

        function testEmailSettings() {
    const button = document.querySelector('button[onclick="testEmailSettings()"]');
    const originalText = button.innerHTML;

    // Show loading state
    button.disabled = true;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending Test Email...';

    // Send AJAX request
    fetch('test-email.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
        }
    })
    .then(response => response.json())
    .then(data => {
        // Reset button
        button.disabled = false;
        button.innerHTML = originalText;

        if (data.success) {
            // Show success message
            showAlert('success', 'Email Test Successful!', data.message);
        } else {
            // Show error message
            showAlert('danger', 'Email Test Failed', data.message);
        }
    })
    .catch(error => {
        // Reset button
        button.disabled = false;
        button.innerHTML = originalText;

        console.error('Email test error:', error);
        showAlert('danger', 'Email Test Error', 'Failed to connect to email test service.');
    });
}

// Helper function to show alerts
function showAlert(type, title, message) {
    const alertContainer = document.querySelector('.container-fluid .row .col-12');
    const alert = document.createElement('div');
    alert.className = `alert alert-${type} alert-dismissible fade show`;
    alert.innerHTML = `
        <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-triangle'}"></i>
        <strong>${title}:</strong> ${message}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    `;

    // Insert after the page title but before existing alerts
    const existingAlert = alertContainer.querySelector('.alert');
    if (existingAlert) {
        alertContainer.insertBefore(alert, existingAlert);
    } else {
        const pageTitle = alertContainer.querySelector('h1').parentElement;
        pageTitle.insertAdjacentElement('afterend', alert);
    }

    // Auto-remove success alerts after 5 seconds
    if (type === 'success') {
        setTimeout(() => {
            if (alert.parentElement) {
                alert.remove();
            }
        }, 5000);
    }
}

       function validateWallets() {
    const button = document.querySelector('button[onclick="validateWallets()"]');
    const originalText = button.innerHTML;

    // Show loading state
    button.disabled = true;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Validating Wallets...';

    // Send AJAX request
    fetch('validate-wallets.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
        }
    })
    .then(response => response.json())
    .then(data => {
        // Reset button
        button.disabled = false;
        button.innerHTML = originalText;

        if (data.success) {
            // Show detailed wallet validation modal
            showWalletValidationModal(data);
        } else {
            // Show error message
            showAlert(data.overall_status || 'danger', 'Wallet Validation Failed', data.message);
        }
    })
    .catch(error => {
        // Reset button
        button.disabled = false;
        button.innerHTML = originalText;

        console.error('Wallet validation error:', error);
        showAlert('danger', 'Wallet Validation Error', 'Failed to connect to wallet validation service.');
    });
}

// Show detailed wallet validation results in a modal
function showWalletValidationModal(data) {
    // Create modal HTML
    const modalHtml = `
        <div class="modal fade" id="walletValidationModal" tabindex="-1">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header bg-${data.overall_status} text-white">
                        <h5 class="modal-title">
                            <i class="fas fa-wallet"></i> Wallet Validation Results
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-${data.overall_status} mb-4">
                            <strong>Summary:</strong> ${data.overall_message}
                        </div>

                        <div class="row mb-4">
                            <div class="col-md-3 text-center">
                                <div class="card border-success">
                                    <div class="card-body">
                                        <h4 class="text-success">${data.summary.valid}</h4>
                                        <small class="text-muted">Valid</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3 text-center">
                                <div class="card border-danger">
                                    <div class="card-body">
                                        <h4 class="text-danger">${data.summary.invalid}</h4>
                                        <small class="text-muted">Invalid</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3 text-center">
                                <div class="card border-warning">
                                    <div class="card-body">
                                        <h4 class="text-warning">${data.summary.not_configured}</h4>
                                        <small class="text-muted">Not Set</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3 text-center">
                                <div class="card border-info">
                                    <div class="card-body">
                                        <h4 class="text-info">${data.summary.total}</h4>
                                        <small class="text-muted">Total</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <h6>Wallet Details:</h6>
                        <div class="list-group">
                            ${Object.entries(data.wallets).map(([name, wallet]) => `
                                <div class="list-group-item d-flex justify-content-between align-items-start">
                                    <div class="ms-2 me-auto">
                                        <div class="fw-bold">
                                            <i class="fas fa-${wallet.icon} text-${wallet.class}"></i> ${name}
                                        </div>
                                        <small class="text-muted">${wallet.address || 'No address configured'}</small>
                                    </div>
                                    <span class="badge bg-${wallet.class} rounded-pill">${wallet.message}</span>
                                </div>
                            `).join('')}
                        </div>

                        <div class="mt-4">
                            <h6>📋 Recommendations:</h6>
                            <ul class="list-unstyled">
                                ${data.recommendations.map(rec => `
                                    <li><i class="fas fa-info-circle text-info"></i> ${rec}</li>
                                `).join('')}
                            </ul>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-primary" onclick="window.location.reload()">
                            <i class="fas fa-edit"></i> Edit Wallet Settings
                        </button>
                    </div>
                </div>
            </div>
        </div>
    `;

    // Remove existing modal if present
    const existingModal = document.getElementById('walletValidationModal');
    if (existingModal) {
        existingModal.remove();
    }

    // Add modal to page and show it
    document.body.insertAdjacentHTML('beforeend', modalHtml);
    const modal = new bootstrap.Modal(document.getElementById('walletValidationModal'));
    modal.show();

    // Clean up modal after it's hidden
    document.getElementById('walletValidationModal').addEventListener('hidden.bs.modal', function() {
        this.remove();
    });
}

        function viewSystemLogs() {
            window.location.href = 'database-management.php?table=system_logs';
        }

        function clearCache() {
            if (confirm('Are you sure you want to clear the system cache?')) {
                alert('Cache clearing - Coming soon!');
            }
        }

        // Show/hide password fields
        document.querySelectorAll('input[type="password"]').forEach(function(input) {
            input.addEventListener('focus', function() {
                this.setAttribute('type', 'text');
            });
            input.addEventListener('blur', function() {
                this.setAttribute('type', 'password');
            });
        });

        // Real-time wallet address validation
        document.getElementById('fees_wallet_evm').addEventListener('input', function() {
            validateEVMAddress(this);
        });

        document.getElementById('donation_wallet_evm').addEventListener('input', function() {
            validateEVMAddress(this);
        });

        document.getElementById('fees_wallet_solana').addEventListener('input', function() {
            validateSolanaAddress(this);
        });

        document.getElementById('donation_wallet_solana').addEventListener('input', function() {
            validateSolanaAddress(this);
        });

        function validateEVMAddress(input) {
            const pattern = /^0x[a-fA-F0-9]{40}$/;
            if (input.value && !pattern.test(input.value)) {
                input.setCustomValidity('Must be a valid EVM address (0x followed by 40 hex characters)');
            } else {
                input.setCustomValidity('');
            }
        }

        function validateSolanaAddress(input) {
            const pattern = /^[1-9A-HJ-NP-Za-km-z]{32,44}$/;
            if (input.value && !pattern.test(input.value)) {
                input.setCustomValidity('Must be a valid Solana address (32-44 base58 characters)');
            } else {
                input.setCustomValidity('');
            }
        }
    </script>
</body>
</html>