<?php
/**
 * craft/includes/bootstrap.php
 *
 * Single entry point for every api/, admin/ and cron/ script that needs the
 * database. Defines ABSPATH when the caller did not, loads config.php once,
 * and exposes one shared PDO as $pdo (and via cc_db()).
 *
 * ABSPATH keeps the convention the api/ and coins/ scripts already use:
 * the WordPress root (the parent of craft/). CRAFT_ROOT is craft/ itself.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
}
if (!defined('CRAFT_ROOT')) {
    define('CRAFT_ROOT', dirname(__DIR__) . '/');
}

require_once CRAFT_ROOT . 'config.php';
require_once CRAFT_ROOT . 'classes/InputSanitizer.php';
require_once CRAFT_ROOT . 'classes/CSRFProtection.php';
require_once CRAFT_ROOT . 'classes/SecurityManager.php';
require_once CRAFT_ROOT . 'includes/chain-rpc.php';

/**
 * Shared PDO connection. Throws PDOException when the DB is unreachable.
 */
function cc_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }
    return $pdo;
}

function cc_start_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function cc_is_admin(): bool {
    cc_start_session();
    return !empty($_SESSION['admin_id']);
}

/**
 * Remember that this browser session created a deployment, so later
 * update/PDF calls can prove ownership without a user account system.
 */
function cc_remember_deployment(int $deploymentId): void {
    cc_start_session();
    $_SESSION['cc_deployments'] = $_SESSION['cc_deployments'] ?? [];
    if (!in_array($deploymentId, $_SESSION['cc_deployments'], true)) {
        $_SESSION['cc_deployments'][] = $deploymentId;
    }
}

function cc_owns_deployment(int $deploymentId): bool {
    cc_start_session();
    return in_array($deploymentId, $_SESSION['cc_deployments'] ?? [], true);
}

/**
 * Read a secure_settings value. Values are normally sodium-encrypted; a few
 * (e.g. infura_api_key used raw by cron) may be stored plain.
 */
function cc_secure_setting(PDO $pdo, string $key): ?string {
    $stmt = $pdo->prepare('SELECT setting_value FROM secure_settings WHERE setting_key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row || $row['setting_value'] === '') {
        return null;
    }
    try {
        return (new SecurityManager())->decryptData($row['setting_value']);
    } catch (Throwable $e) {
        return $row['setting_value'];
    }
}

/**
 * Server-side RPC URL for a chain: the Admin Infura key when set (ETH/SEPOLIA or a
 * placeholder URL), otherwise the stored or public endpoint. Never sent to the browser.
 */
function cc_chain_rpc_url(PDO $pdo, array $chain): string {
    return cc_server_rpc_url($chain, cc_secure_setting($pdo, 'infura_api_key'));
}

/**
 * Minimal JSON-RPC client (curl). Returns the "result" field.
 */
function cc_json_rpc(string $url, string $method, array $params) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ]),
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $status !== 200) {
        throw new RuntimeException("RPC $method failed (HTTP $status)");
    }
    // Solana u64 amounts (e.g. maximumFee) can exceed PHP_INT_MAX: keep them exact as strings.
    $json = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($json) || isset($json['error'])) {
        throw new RuntimeException("RPC $method returned an error");
    }
    return $json['result'] ?? null;
}

/**
 * Hex quantity ("0x1bc16d674ec80000") to a base-10 integer string, no bcmath needed.
 */
function cc_hex_to_dec(string $hex): string {
    $hex = strtolower(preg_replace('/^0x/i', '', $hex));
    if ($hex === '' || !ctype_xdigit($hex)) {
        return '0';
    }
    $dec = '0';
    foreach (str_split($hex) as $nibble) {
        $carry = hexdec($nibble);
        $out = '';
        for ($i = strlen($dec) - 1; $i >= 0; $i--) {
            $v = ((int) $dec[$i]) * 16 + $carry;
            $out = ($v % 10) . $out;
            $carry = intdiv($v, 10);
        }
        while ($carry > 0) {
            $out = ($carry % 10) . $out;
            $carry = intdiv($carry, 10);
        }
        $dec = ltrim($out, '0') ?: '0';
    }
    return $dec;
}

/**
 * Compare two non-negative base-10 integer strings. Returns -1, 0 or 1.
 */
function cc_dec_cmp(string $a, string $b): int {
    $a = ltrim($a, '0') ?: '0';
    $b = ltrim($b, '0') ?: '0';
    if (strlen($a) !== strlen($b)) {
        return strlen($a) <=> strlen($b);
    }
    return strcmp($a, $b) <=> 0;
}

function cc_json_error(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

try {
    $pdo = cc_db();
} catch (PDOException $e) {
    error_log('CoinCrafter DB connection failed: ' . $e->getMessage());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Database connection failed\n");
        exit(1);
    }
    cc_json_error(503, 'Service temporarily unavailable');
}
