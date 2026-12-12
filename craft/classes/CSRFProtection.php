<?php
// /craft/classes/CSRFProtection.php
// Never log token values: they are bearer secrets for the session.
class CSRFProtection {
    private const MAX_AGE_SECONDS = 3600;

    public static function generateToken() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['csrf_token'] = $token;
        $_SESSION['csrf_token_time'] = time();
        return $token;
    }

    public static function validateToken($token) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!is_string($token) || $token === '') {
            return false;
        }
        if (!isset($_SESSION['csrf_token'], $_SESSION['csrf_token_time'])) {
            error_log('CSRFProtection: session token missing');
            return false;
        }
        if (time() - $_SESSION['csrf_token_time'] > self::MAX_AGE_SECONDS) {
            error_log('CSRFProtection: token expired');
            unset($_SESSION['csrf_token'], $_SESSION['csrf_token_time']);
            return false;
        }
        $result = hash_equals($_SESSION['csrf_token'], $token);
        if (!$result) {
            error_log('CSRFProtection: token mismatch');
        }
        return $result;
    }

    public static function getTokenField() {
        $token = self::generateToken();
        return "<input type='hidden' name='csrf_token' value='{$token}'>";
    }
}
