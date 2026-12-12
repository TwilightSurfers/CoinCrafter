<?php
// /craft/admin/test-email.php
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';
require_once '../classes/SecurityManager.php';
// PHPMailer comes from Composer (craft/composer.json -> craft/vendor/).
if (!is_file(__DIR__ . '/../vendor/autoload.php')) {
    http_response_code(503);
    exit('PHPMailer is not installed. Run composer install in craft/.');
}
require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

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

try {
    // Database connection
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // Load SMTP settings from database
    $security = new SecurityManager();
    $settings = [];
    
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM secure_settings WHERE setting_key IN ('smtp_host', 'smtp_username', 'smtp_password', 'smtp_port', 'admin_email')");
    $stmt->execute();
    
    while ($row = $stmt->fetch()) {
        try {
            $settings[$row['setting_key']] = $security->decryptData($row['setting_value']);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Failed to decrypt SMTP settings']);
            exit;
        }
    }

    // Validate required settings
    $requiredSettings = ['smtp_host', 'smtp_username', 'smtp_password', 'smtp_port'];
    $missingSettings = [];
    
    foreach ($requiredSettings as $setting) {
        if (!isset($settings[$setting]) || empty($settings[$setting])) {
            $missingSettings[] = $setting;
        }
    }
    
    if (!empty($missingSettings)) {
        echo json_encode([
            'success' => false, 
            'message' => 'Missing required SMTP settings: ' . implode(', ', $missingSettings)
        ]);
        exit;
    }

    // Get test email recipient (use admin_email if set, otherwise smtp_username)
    $testRecipient = $settings['admin_email'] ?? $settings['smtp_username'];
    
    if (empty($testRecipient)) {
        echo json_encode([
            'success' => false, 
            'message' => 'No recipient email configured. Please set admin_email in settings.'
        ]);
        exit;
    }

    // Set execution timeout to prevent infinite loops
    set_time_limit(30); // Maximum 30 seconds execution
    
    // Create PHPMailer instance
    $mail = new PHPMailer(true);

    // Server settings with timeout protection
    $mail->isSMTP();
    $mail->Host       = $settings['smtp_host'];
    $mail->SMTPAuth   = true;
    $mail->Username   = $settings['smtp_username'];
    $mail->Password   = $settings['smtp_password'];
    
    // SiteGround and most hosting providers use SSL on port 465, STARTTLS on port 587
    $port = (int)$settings['smtp_port'];
    if ($port == 465) {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; // SSL
    } elseif ($port == 587) {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS; // STARTTLS
    } else {
        // Default to STARTTLS for other ports
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    }
    $mail->Port = $port;
    
    // Critical timeout settings to prevent hanging
    $mail->Timeout = 10;           // Connection timeout (10 seconds)
    $mail->SMTPKeepAlive = false;  // Close connection after sending
    
    // SMTP options for better compatibility (especially SiteGround)
    $mail->SMTPOptions = array(
        'ssl' => array(
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'cafile' => false
        ),
        'tls' => array(
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true
        )
    );

    // Enable verbose debug output for troubleshooting (optional)
    // $mail->SMTPDebug = SMTP::DEBUG_SERVER;
    
    // Additional SiteGround compatibility settings
    $mail->SMTPAutoTLS = false;    // Disable automatic TLS
    $mail->Debugoutput = 'error_log'; // Send debug to error log if enabled

    // Recipients
    $mail->setFrom($settings['smtp_username'], 'Coin Crafter Pro');
    $mail->addAddress($testRecipient);
    $mail->addReplyTo($settings['smtp_username'], 'Coin Crafter Pro');

    // Content
    $mail->isHTML(true);
    $mail->Subject = 'Coin Crafter Pro - SMTP Test Email';
    
    $testTime = date('Y-m-d H:i:s');
    $serverInfo = $_SERVER['SERVER_NAME'] ?? 'Unknown Server';
    
    $mail->Body = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background: #007bff; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background: #f8f9fa; }
            .footer { padding: 10px; text-align: center; color: #666; font-size: 12px; }
            .success { color: #28a745; font-weight: bold; }
            .info { background: #e3f2fd; padding: 15px; border-left: 4px solid #2196f3; margin: 15px 0; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>🎉 SMTP Test Successful!</h1>
            </div>
            <div class='content'>
                <h2 class='success'>✅ Your email settings are working correctly!</h2>
                
                <div class='info'>
                    <h3>Test Details:</h3>
                    <ul>
                        <li><strong>Server:</strong> {$serverInfo}</li>
                        <li><strong>Test Time:</strong> {$testTime}</li>
                        <li><strong>SMTP Host:</strong> {$settings['smtp_host']}</li>
                        <li><strong>SMTP Port:</strong> {$settings['smtp_port']}</li>
                        <li><strong>From:</strong> {$settings['smtp_username']}</li>
                        <li><strong>To:</strong> {$testRecipient}</li>
                    </ul>
                </div>
                
                <p>This test email confirms that:</p>
                <ul>
                    <li>✅ SMTP connection is working</li>
                    <li>✅ Authentication credentials are valid</li>
                    <li>✅ Email delivery is functional</li>
                    <li>✅ Settings are properly encrypted/decrypted</li>
                </ul>
                
                <p>You can now receive admin notifications and system alerts.</p>
            </div>
            <div class='footer'>
                <p>This is an automated test message from Coin Crafter Pro Admin Panel</p>
            </div>
        </div>
    </body>
    </html>";

    // Alt body for non-HTML mail clients
    $mail->AltBody = "SMTP Test Successful!\n\n" .
                     "Your email settings are working correctly.\n\n" .
                     "Test Time: {$testTime}\n" .
                     "SMTP Host: {$settings['smtp_host']}\n" .
                     "SMTP Port: {$settings['smtp_port']}\n" .
                     "From: {$settings['smtp_username']}\n" .
                     "To: {$testRecipient}\n\n" .
                     "This test email confirms that SMTP connection, authentication, and delivery are all functional.";

    // Send the email
    $mail->send();
    
    echo json_encode([
        'success' => true, 
        'message' => "Test email sent successfully to {$testRecipient}! Check your inbox.",
        'details' => [
            'recipient' => $testRecipient,
            'smtp_host' => $settings['smtp_host'],
            'smtp_port' => $settings['smtp_port'],
            'sent_at' => $testTime
        ]
    ]);

} catch (Exception $e) {
    error_log("Email test failed: " . $e->getMessage());
    
    // Return user-friendly error message
    $errorMessage = $e->getMessage();
    
    // Common SMTP error translations (including timeout issues)
    if (strpos($errorMessage, 'SMTP connect() failed') !== false) {
        $errorMessage = 'Failed to connect to SMTP server. Check host and port settings.';
    } elseif (strpos($errorMessage, 'SMTP Error: Could not authenticate') !== false) {
        $errorMessage = 'SMTP authentication failed. Check username and password.';
    } elseif (strpos($errorMessage, 'Connection refused') !== false) {
        $errorMessage = 'Connection refused by SMTP server. Check firewall and port settings.';
    } elseif (strpos($errorMessage, 'timed out') !== false || strpos($errorMessage, 'timeout') !== false) {
        $errorMessage = 'Connection timed out. SMTP server may be unreachable or overloaded.';
    } elseif (strpos($errorMessage, 'SSL') !== false) {
        $errorMessage = 'SSL/TLS connection failed. Try using port 587 (STARTTLS) instead of 465 (SSL).';
    } elseif (strpos($errorMessage, 'Certificate') !== false) {
        $errorMessage = 'SSL certificate verification failed. This is common with shared hosting.';
    }
    
    echo json_encode([
        'success' => false, 
        'message' => 'Email test failed: ' . $errorMessage,
        'technical_details' => $e->getMessage(),
        'suggestions' => [
            'Check SMTP host and port settings',
            'Verify username and password are correct',
            'Try port 587 (STARTTLS) if using 465 (SSL)',
            'Contact hosting provider if issues persist'
        ]
    ]);
    
} catch (PDOException $e) {
    error_log("Database error in email test: " . $e->getMessage());
    echo json_encode([
        'success' => false, 
        'message' => 'Database error while loading SMTP settings'
    ]);
    
} catch (Exception $e) {
    error_log("General error in email test: " . $e->getMessage());
    echo json_encode([
        'success' => false, 
        'message' => 'Unexpected error occurred during email test'
    ]);
}
?>