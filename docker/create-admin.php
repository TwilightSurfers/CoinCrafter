<?php
/**
 * Local Docker mirror only: creates (or resets) an admin login.
 *
 *   docker compose exec web php /usr/local/bin/create-admin.php <username> <password>
 *
 * Uses the app's own SecurityManager, so the row matches what install.php writes.
 * install.php is skipped locally because the bind-mounted craft/.installed marker
 * from your working copy makes it redirect to the login page.
 */
if (PHP_SAPI !== 'cli' || getenv('COINCRAFTER_DOCKER') !== '1') {
    fwrite(STDERR, "Run this inside the Docker web container only.\n");
    exit(1);
}
if ($argc !== 3 || strlen($argv[2]) < 8) {
    fwrite(STDERR, "Usage: create-admin.php <username> <password of 8+ characters>\n");
    exit(1);
}

require '/var/www/html/craft/includes/bootstrap.php';

$security = new SecurityManager();
$hash = $security->hashPassword($argv[2]);
$email = $security->encryptData($argv[1] . '@localhost.test');

$pdo = cc_db();
$exists = $pdo->prepare('SELECT id FROM admin_users WHERE username = ?');
$exists->execute([$argv[1]]);
if ($exists->fetchColumn() !== false) {
    $pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE username = ?')->execute([$hash, $argv[1]]);
    echo "Reset password for admin '{$argv[1]}'.\n";
} else {
    $pdo->prepare("INSERT INTO admin_users (username, password_hash, email, role, created_at) VALUES (?, ?, ?, 'SUPER_ADMIN', NOW())")
        ->execute([$argv[1], $hash, $email]);
    echo "Created admin '{$argv[1]}'.\n";
}
