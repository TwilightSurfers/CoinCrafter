<?php
/**
 * craft/config.example.php
 *
 * Copy to craft/config.php on the server and fill in real values.
 * config.php is gitignored and excluded by upload-and-refresh.cmd, so the
 * live file is never overwritten by a deploy.
 *
 * Every entry script defines ABSPATH (directly or through includes/bootstrap.php)
 * before loading this file.
 */

if (!defined('ABSPATH')) {
    exit;
}

// ── Database ──────────────────────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'your_database_name');
define('DB_USER', 'your_database_user');
define('DB_PASS', 'your_database_password');

// ── Installer ─────────────────────────────────────────────────────────────────
// install.php returns 404 unless this is true (or CC_ALLOW_INSTALL=1 is set in
// the environment). Turn it on only while running the installer once.
define('CC_ALLOW_INSTALL', false);

// ── Session hardening (must run before any session_start()) ──────────────────
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');

// Wallets (fees_wallet_evm, donation_wallet_evm, ...) and the Infura key are
// stored encrypted in the secure_settings table via admin/settings.php, not here.
