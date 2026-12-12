<?php
// /craft/admin/log-error.php
// Admin-only: records a client-side error report into system_logs.
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json');

if (!cc_is_admin()) {
    cc_json_error(403, 'Admin login required');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cc_json_error(405, 'Method not allowed');
}
if (!CSRFProtection::validateToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''))) {
    cc_json_error(403, 'Invalid CSRF token');
}

try {
    $error = InputSanitizer::sanitizeString($_POST['error'] ?? '', 1000);
    $stack = InputSanitizer::sanitizeString($_POST['stack'] ?? '', 5000);

    $pdo->prepare("
        INSERT INTO system_logs (log_type, severity, message, context, created_at)
        VALUES ('ERROR', 'MEDIUM', ?, ?, NOW())
    ")->execute([
        'JavaScript CSP violation',
        json_encode(['error' => $error, 'stack' => $stack, 'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? ''])
    ]);

    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('Error logging failed: ' . $e->getMessage());
    cc_json_error(500, 'Could not record error');
}
