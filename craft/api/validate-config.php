<?php
// /api/validate-config.php (Version 2.0)
// Validates token parameters against JSON rules from the database.

define('ABSPATH', dirname(__DIR__, 2) . '/');

require_once '../config.php';
require_once '../classes/CSRFProtection.php';
require_once '../classes/InputSanitizer.php';

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Method not allowed', 405);
    }

    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON data', 400);
    }

    if (!CSRFProtection::validateToken($data['csrf_token'] ?? '')) {
        throw new Exception('Invalid CSRF token', 403);
    }

    // --- Core Validation Logic ---
    $chainId = InputSanitizer::sanitizeString($data['chain_id'] ?? '');
    $tierId = InputSanitizer::sanitizeString($data['tier_id'] ?? '');
    $templateId = InputSanitizer::sanitizeString($data['template_id'] ?? '');

    if (empty($chainId) || empty($tierId) || empty($templateId)) {
        throw new Exception('Missing required identifiers: chain, tier, or template.', 400);
    }

    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $pdo->prepare(
        "SELECT validation_rules FROM available_contracts
         WHERE chain_id = ? AND tier_id = ? AND template_id = ? AND status = 'ACTIVE'"
    );
    $stmt->execute([$chainId, $tierId, $templateId]);
    $contract = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$contract || empty($contract['validation_rules'])) {
        // If no rules are found in the DB, we pass validation.
        // This allows for contracts that might not have complex forms.
        echo json_encode(['success' => true, 'message' => 'Configuration is valid (no specific rules found).']);
        exit;
    }

    $validationRules = json_decode($contract['validation_rules'], true);
    $errors = [];

    foreach ($validationRules as $fieldName => $rules) {
        $value = isset($data[$fieldName]) ? trim($data[$fieldName]) : '';

        if (isset($rules['required']) && $rules['required'] && $value === '') {
            $errors[] = "Field '{$fieldName}' is required.";
            continue; // Don't run other checks if it's missing but required
        }

        if ($value !== '') {
            if (isset($rules['pattern']) && !preg_match("/{$rules['pattern']}/", $value)) {
                $errors[] = "Invalid format for '{$fieldName}'.";
            }
            if (isset($rules['min']) && is_numeric($value) && (float)$value < $rules['min']) {
                $errors[] = "'{$fieldName}' is below the minimum value of {$rules['min']}.";
            }
            if (isset($rules['max']) && is_numeric($value) && (float)$value > $rules['max']) {
                $errors[] = "'{$fieldName}' exceeds the maximum value of {$rules['max']}.";
            }
        }
    }

    if (!empty($errors)) {
        throw new Exception(implode(' ', $errors), 400);
    }

    echo json_encode(['success' => true, 'message' => 'Configuration is valid.']);

} catch (Exception $e) {
    http_response_code($e->getCode() > 0 ? $e->getCode() : 400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_code' => 'VALIDATION_ERROR'
    ]);
}