<?php
// /craft/classes/InputSanitizer.php
class InputSanitizer {
    public static function sanitizeString($input, $maxLength = null) {
        $sanitized = htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
        if ($maxLength && strlen($sanitized) > $maxLength) {
            $sanitized = substr($sanitized, 0, $maxLength);
        }
        return $sanitized;
    }

    public static function sanitizeNumeric($input, $allowDecimal = false) {
        if ($allowDecimal) {
            return filter_var($input, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        }
        return filter_var($input, FILTER_SANITIZE_NUMBER_INT);
    }

    public static function sanitizeWalletAddress($input) {
        return preg_replace('/[^0-9a-fA-Fx]/', '', $input);
    }

    public static function sanitizeEmail($email) {
        return filter_var(trim($email), FILTER_SANITIZE_EMAIL);
    }
}