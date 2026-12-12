<?php
// /craft/admin/get-record.php
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';
require_once '../classes/SecurityManager.php';

session_start();

// Check admin authentication
if (!isset($_SESSION['admin_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

// Set JSON header
header('Content-Type: application/json');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $table = $_GET['table'] ?? '';
    $id = $_GET['id'] ?? 0;

    // Validate table name (security check)
    $allowedTables = ['chains', 'tiers', 'contract_templates', 'available_contracts', 'deployments', 'admin_users', 'secure_settings', 'gas_prices', 'email_logs', 'system_logs', 'admin_audit_log'];
    
    if (!in_array($table, $allowedTables)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid table']);
        exit;
    }

    if ($table && $id) {
        // Use backticks for table name and parameterized query for ID
        $stmt = $pdo->prepare("SELECT * FROM `$table` WHERE id = ?");
        $stmt->execute([$id]);
        $record = $stmt->fetch();

        if (!$record) {
            http_response_code(404);
            echo json_encode(['error' => 'Record not found']);
            exit;
        }

        $security = new SecurityManager();

        // Handle encrypted fields
        if ($table === 'admin_users') {
            if (isset($record['email'])) {
                try {
                    $record['email'] = $security->decryptData($record['email']);
                } catch (Exception $e) {
                    $record['email'] = '[Decryption Error]';
                }
            }
            // Don't send password hash for editing - it should be empty for new password input
            if (isset($record['password_hash'])) {
                $record['password_hash'] = '';
            }
        } elseif ($table === 'secure_settings') {
            if (isset($record['setting_value'])) {
                try {
                    $record['setting_value'] = $security->decryptData($record['setting_value']);
                } catch (Exception $e) {
                    $record['setting_value'] = '[Decryption Error]';
                }
            }
        }

        // Convert JSON fields to pretty-printed JSON for editing
        foreach ($record as $key => $value) {
            if (is_string($value) && (strpos($key, 'json') !== false || $key === 'form_options' || $key === 'training_guide_text' || $key === 'context' || $key === 'details')) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $record[$key] = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                }
            }
        }

        echo json_encode($record);
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Missing table or id parameter']);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
}
?>