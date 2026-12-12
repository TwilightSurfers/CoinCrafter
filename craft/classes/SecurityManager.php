<?php
// /craft/classes/SecurityManager.php
class SecurityManager {
    private $encryptionKey;

    public function __construct() {
        $this->encryptionKey = $this->getOrCreateEncryptionKey();
    }

    private function getOrCreateEncryptionKey() {
        $keyFile = __DIR__ . '/../storage/.encryption_key';
        if (!file_exists(__DIR__ . '/../storage')) {
            mkdir(__DIR__ . '/../storage', 0755, true);
        }

        if (file_exists($keyFile)) {
            return file_get_contents($keyFile);
        }

        $key = sodium_crypto_secretbox_keygen();
        file_put_contents($keyFile, $key);
        chmod($keyFile, 0600);
        return $key;
    }

    public function encryptData($data) {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $encrypted = sodium_crypto_secretbox($data, $nonce, $this->encryptionKey);
        return base64_encode($nonce . $encrypted);
    }

    public function decryptData($encryptedData) {
        $data = base64_decode($encryptedData);
        $nonce = substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $encrypted = substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $decrypted = sodium_crypto_secretbox_open($encrypted, $nonce, $this->encryptionKey);
        if ($decrypted === false) {
            throw new Exception('Failed to decrypt data');
        }
        return $decrypted;
    }

    public function hashPassword($password) {
        // Try Argon2ID first with single thread, fallback to Argon2I, then to bcrypt
        try {
            // Try Argon2ID with single thread (most secure)
            return password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost' => 4,
                'threads' => 1  // Changed from 3 to 1
            ]);
        } catch (Exception $e) {
            try {
                // Fallback to Argon2I
                return password_hash($password, PASSWORD_ARGON2I, [
                    'memory_cost' => 65536,
                    'time_cost' => 4
                ]);
            } catch (Exception $e2) {
                // Final fallback to bcrypt (widely supported)
                return password_hash($password, PASSWORD_BCRYPT, [
                    'cost' => 12
                ]);
            }
        }
    }

    public function verifyPassword($password, $hash) {
        return password_verify($password, $hash);
    }

    public function generateSecureToken($length = 32) {
        return bin2hex(random_bytes($length));
    }
}