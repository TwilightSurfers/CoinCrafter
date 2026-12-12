<?php
/**
 * craft/config.docker.php — LOCAL DOCKER ONLY.
 *
 * docker-compose.yml mounts this file as craft/config.php inside the web
 * container, so every entry point works unchanged. All values come from the
 * compose environment; nothing here is a real secret. It refuses to load
 * outside the container, and upload-and-refresh.cmd never uploads it.
 */

if (!defined('ABSPATH')) {
    exit;
}
if (getenv('COINCRAFTER_DOCKER') !== '1') {
    http_response_code(500);
    exit('config.docker.php is for the local Docker mirror only.');
}

define('DB_HOST', getenv('CC_DB_HOST') ?: 'db');
define('DB_NAME', getenv('CC_DB_NAME') ?: 'coincrafter');
define('DB_USER', getenv('CC_DB_USER') ?: 'coincrafter');
define('DB_PASS', getenv('CC_DB_PASS') ?: '');

// install.php also accepts CC_ALLOW_INSTALL=1 from the environment.
define('CC_ALLOW_INSTALL', getenv('CC_ALLOW_INSTALL') === '1');

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');
