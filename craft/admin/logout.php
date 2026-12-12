<?php
/**
 * Admin Logout Handler
 * Destroys the session, clears cookies, writes an audit row, and redirects to login.
 * Schema changes (admin_users.last_logout) live in database/migrations/, not here.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

cc_start_session();

$adminId = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : 0;

if ($adminId <= 0) {
    header('Location: login.php?no_session=1');
    exit;
}

try {
    $pdo->prepare("
        INSERT INTO admin_audit_log (admin_user_id, action, table_name, record_id, details, created_at)
        VALUES (?, 'LOGOUT', 'admin_users', ?, ?, NOW())
    ")->execute([
        $adminId,
        $adminId,
        json_encode([
            'session_duration_seconds' => isset($_SESSION['login_time']) ? time() - $_SESSION['login_time'] : 0,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? 'unknown', 0, 255),
        ]),
    ]);
    $pdo->prepare('UPDATE admin_users SET last_logout = NOW() WHERE id = ?')->execute([$adminId]);
} catch (Throwable $e) {
    // Never block a logout on audit logging.
    error_log('Logout audit failed: ' . $e->getMessage());
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}
foreach (['admin_remember', 'admin_token', 'cc_admin_session', 'cc_remember_me'] as $cookieName) {
    if (isset($_COOKIE[$cookieName])) {
        setcookie($cookieName, '', time() - 3600, '/', '', true, true);
    }
}
session_destroy();

header('Location: login.php?logged_out=1');
exit;
