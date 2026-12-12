<?php
// /craft/install.php - CORRECTED VERSION
define('ABSPATH', __DIR__ . '/');
require_once 'config.php';
require_once 'classes/SecurityManager.php';
require_once 'classes/CSRFProtection.php';
require_once 'classes/InputSanitizer.php';

// The installer seeds the DB and creates the first admin. It must never be
// reachable on a live site unless someone turns it on on purpose:
//   CC_ALLOW_INSTALL=1 in the environment, or define('CC_ALLOW_INSTALL', true) in config.php.
$installAllowed = getenv('CC_ALLOW_INSTALL') === '1'
    || (defined('CC_ALLOW_INSTALL') && CC_ALLOW_INSTALL === true);
if (!$installAllowed) {
    http_response_code(404);
    exit('Not found');
}

// Start session only once and ensure it's working
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function seedEssentialData($pdo) {
    // Seed basic chains if none exist
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM chains");
    $stmt->execute();
    if ($stmt->fetch()['count'] == 0) {
        $chains = [
            ['BASE', 'Base Chain', 'https://mainnet.base.org', 'https://basescan.org', '0x2105', 'ETH'],
            ['ETH', 'Ethereum', 'https://mainnet.infura.io/v3/{INFURA_KEY}', 'https://etherscan.io', '0x1', 'ETH'],
            ['BNB', 'BNB Chain', 'https://bsc-dataseed.binance.org/', 'https://bscscan.com', '0x38', 'BNB'],
            ['POLY', 'Polygon', 'https://polygon-rpc.com/', 'https://polygonscan.com', '0x89', 'MATIC'],
            ['AVAX', 'Avalanche', 'https://api.avax.network/ext/bc/C/rpc', 'https://snowtrace.io', '0xa86a', 'AVAX'],
            ['SOL', 'Solana', 'https://api.mainnet-beta.solana.com', 'https://solscan.io', 'SOL', 'SOL']
        ];
        
        $stmt = $pdo->prepare("INSERT IGNORE INTO chains (id, name, rpc_url, explorer_url, chain_id_hex, native_token) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($chains as $chain) {
            $stmt->execute($chain);
        }
    }
    
    // Seed basic tiers if none exist
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM tiers");
    $stmt->execute();
    if ($stmt->fetch()['count'] == 0) {
        $tiers = [
            ['BASIC', 'Basic', 'Free tier with essential token features', 0.00],
            ['ADVANCED', 'Advanced', 'Enhanced features for growing projects', 15.00],
            ['PREMIUM', 'Premium', 'Full-featured with advanced tokenomics', 32.00]
        ];
        
        $stmt = $pdo->prepare("INSERT IGNORE INTO tiers (id, name, description, platform_fee_usd) VALUES (?, ?, ?, ?)");
        foreach ($tiers as $tier) {
            $stmt->execute($tier);
        }
    }
    
    // Seed basic contract templates if none exist
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM contract_templates");
    $stmt->execute();
    if ($stmt->fetch()['count'] == 0) {
        $templates = [
            ['BASIC_ERC20', 'Basic ERC20 Token', 'Standard ERC20 with mint/burn capabilities', 'OpenZeppelin', '2023-05-01', 'https://openzeppelin.com/security-audits/'],
            ['BASIC_REFLECTION', 'Basic Reflection Token', 'Token with holder rewards through reflections', 'CertiK', '2024-02-15', 'https://certik.com/projects/safemoon']
        ];
        
        $stmt = $pdo->prepare("INSERT IGNORE INTO contract_templates (id, name, description, audit_firm, audit_date, audit_report_url) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($templates as $template) {
            $stmt->execute($template);
        }
    }
}

$installComplete = file_exists(__DIR__ . '/.installed');
$errors = [];
$success = '';

if ($installComplete) {
    header('Location: admin/login.php');
    exit;
}

try {
    // Initialize PDO connection
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
        ]
    );

    // Use simpler CSRF validation
    $csrfValid = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_SESSION['csrf_token']) && isset($_POST['csrf_token']) && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
            $csrfValid = true;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrfValid) {
        $step = $_POST['step'] ?? '1';

        if ($step === '1') {
            // Use safe schema that won't destroy existing data
            $schemaFile = __DIR__ . '/database/schema-safe.sql';
            if (!file_exists($schemaFile)) {
                throw new Exception('Safe schema file not found: ' . $schemaFile);
            }

            $schema = file_get_contents($schemaFile);
            $queries = array_filter(array_map('trim', explode(';', $schema)), fn($q) => !empty($q));

            foreach ($queries as $query) {
                if (!empty($query)) {
                    $pdo->exec($query);
                }
            }

            seedEssentialData($pdo);
            $success = 'Database tables created/verified successfully. Essential data added where missing.';
            
        } elseif ($step === '2') {
            // Check if admin users already exist
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM admin_users");
            $stmt->execute();
            $adminCount = $stmt->fetch()['count'];
            
            if ($adminCount > 0) {
                $errors[] = 'Admin users already exist (' . $adminCount . ' found). If you need to create additional admins, use the admin panel after installation.';
            } else {
                $username = InputSanitizer::sanitizeString($_POST['username'] ?? '', 50);
                $email = InputSanitizer::sanitizeEmail($_POST['email'] ?? '');
                $password = $_POST['password'] ?? '';

                // FIXED: Better username validation - allow emails or regular usernames
                $usernameValid = false;
                if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
                    // It's an email, which is valid
                    $usernameValid = true;
                } elseif (preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username)) {
                    // It's a regular username (alphanumeric + underscore)
                    $usernameValid = true;
                }

                if (strlen($password) < 12) {
                    $errors[] = 'Password must be at least 12 characters.';
                } elseif (!$usernameValid) {
                    $errors[] = 'Username must be either a valid email address or 3-50 alphanumeric characters (underscore allowed).';
                } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'Invalid email address.';
                } else {
                    $security = new SecurityManager();
                    $passwordHash = $security->hashPassword($password);
                    $encryptedEmail = $security->encryptData($email);

                    // Check if username already exists
                    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM admin_users WHERE username = ?");
                    $stmt->execute([$username]);
                    $existingUser = $stmt->fetch()['count'];

                    if ($existingUser > 0) {
                        $errors[] = 'Username already exists. Please choose a different username.';
                    } else {
                        $stmt = $pdo->prepare("
                            INSERT INTO admin_users (username, password_hash, email, role, created_at)
                            VALUES (?, ?, ?, 'SUPER_ADMIN', NOW())
                        ");
                        
                        if ($stmt->execute([$username, $passwordHash, $encryptedEmail])) {
                            $success = 'Admin account created successfully for username: ' . htmlspecialchars($username);
                        } else {
                            $errors[] = 'Failed to create admin account.';
                        }
                    }
                }
            }
            
        } elseif ($step === '3') {
            $security = new SecurityManager();
            $apiKeys = [
                'coingecko_api_key' => InputSanitizer::sanitizeString($_POST['coingecko_api_key'] ?? ''),
                'infura_api_key' => InputSanitizer::sanitizeString($_POST['infura_api_key'] ?? ''),
                'solana_rpc_key' => InputSanitizer::sanitizeString($_POST['solana_rpc_key'] ?? ''),
                'smtp_host' => InputSanitizer::sanitizeString($_POST['smtp_host'] ?? ''),
                'smtp_username' => InputSanitizer::sanitizeString($_POST['smtp_username'] ?? ''),
                'smtp_password' => InputSanitizer::sanitizeString($_POST['smtp_password'] ?? ''),
                'smtp_port' => InputSanitizer::sanitizeNumeric($_POST['smtp_port'] ?? '', false)
            ];

            $stmt = $pdo->prepare("
                INSERT INTO secure_settings (setting_key, setting_value, updated_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ");

            foreach ($apiKeys as $key => $value) {
                if ($value !== '') {
                    $encryptedValue = $security->encryptData($value);
                    $stmt->execute([$key, $encryptedValue, $encryptedValue]);
                }
            }

            file_put_contents(__DIR__ . '/.installed', '1');
            $success = 'Installation completed successfully. Redirecting to admin login...';
            header('Refresh: 3; URL=admin/login.php');
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $errors[] = 'Security token validation failed. Please try again.';
    }
} catch (Exception $e) {
    $errors[] = 'Installation error: ' . htmlspecialchars($e->getMessage());
    error_log("Installation error: " . $e->getMessage() . "\n" . $e->getTraceAsString(), 3, __DIR__ . '/storage/logs/error.log');
}

// Generate a fresh CSRF token for the form
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['csrf_token_time'] = time();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self' https://cdn.jsdelivr.net; img-src 'self' data:; connect-src 'self';">
    <title>Coin Crafter Pro - Installation</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="/craft/assets/css/admin.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-5">
        <h1 class="mb-4">Coin Crafter Pro - Installation</h1>
        
        <div class="alert alert-info">
            <strong>Safe Installation:</strong> This installer preserves existing data and only adds missing tables/records.
        </div>

        <?php if ($errors): ?>
            <div class="alert alert-danger">
                <?php foreach ($errors as $error): ?>
                    <p><?php echo htmlspecialchars($error); ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <?php if (!$installComplete): ?>
            <form method="POST" class="mb-4">
                <h3>Step 1: Database Setup</h3>
                <p>Verify/create database tables and add missing essential data. <strong>Existing data will be preserved.</strong></p>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="step" value="1">
                <button type="submit" class="btn btn-primary">Verify Database Tables</button>
            </form>

            <form method="POST" class="mb-4">
                <h3>Step 2: Create Admin Account</h3>
                <p><em>Skip if you already have admin users.</em></p>
                <div class="mb-3">
                    <label for="username" class="form-label">Username</label>
                    <input type="text" class="form-control" id="username" name="username" required>
                    <div class="form-text">Can be an email address or 3-50 alphanumeric characters (underscore allowed).</div>
                </div>
                <div class="mb-3">
                    <label for="email" class="form-label">Email</label>
                    <input type="email" class="form-control" id="email" name="email" required>
                    <div class="form-text">Used for admin notifications (different from username).</div>
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required>
                    <div class="form-text">Must be at least 12 characters long.</div>
                </div>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="step" value="2">
                <button type="submit" class="btn btn-primary">Create Admin Account</button>
            </form>

            <form method="POST">
                <h3>Step 3: Configure Settings (Optional)</h3>
                <p><em>All fields are optional and can be configured later in the admin panel.</em></p>
                
                <h5>API Keys (Optional)</h5>
                <div class="mb-3">
                    <label for="coingecko_api_key" class="form-label">CoinGecko API Key (Optional)</label>
                    <input type="text" class="form-control" id="coingecko_api_key" name="coingecko_api_key">
                </div>
                <div class="mb-3">
                    <label for="infura_api_key" class="form-label">Infura API Key (Optional)</label>
                    <input type="text" class="form-control" id="infura_api_key" name="infura_api_key">
                </div>
                <div class="mb-3">
                    <label for="solana_rpc_key" class="form-label">Solana RPC Key (Optional)</label>
                    <input type="text" class="form-control" id="solana_rpc_key" name="solana_rpc_key">
                </div>
                
                <h5>Email Settings (Optional)</h5>
                <p class="text-muted">Required only for admin email reports and error notifications.</p>
                <div class="mb-3">
                    <label for="smtp_host" class="form-label">SMTP Host</label>
                    <input type="text" class="form-control" id="smtp_host" name="smtp_host" placeholder="e.g., smtp.gmail.com">
                </div>
                <div class="mb-3">
                    <label for="smtp_username" class="form-label">SMTP Username</label>
                    <input type="text" class="form-control" id="smtp_username" name="smtp_username" placeholder="e.g., your-email@gmail.com">
                </div>
                <div class="mb-3">
                    <label for="smtp_password" class="form-label">SMTP Password</label>
                    <input type="password" class="form-control" id="smtp_password" name="smtp_password" placeholder="App password or regular password">
                </div>
                <div class="mb-3">
                    <label for="smtp_port" class="form-label">SMTP Port</label>
                    <input type="number" class="form-control" id="smtp_port" name="smtp_port" value="587" placeholder="587">
                </div>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="step" value="3">
                <button type="submit" class="btn btn-primary">Complete Installation</button>
            </form>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.min.js" integrity="sha384-89aa4glufciPv46aKltztWQEmk+Tu9W2RhzXr6VcnUUEub7F8+06RcL2RYLCOHUq" crossorigin="anonymous"></script>
</body>
</html>