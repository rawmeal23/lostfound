<?php
declare(strict_types=1);

// Settings that belong to ONE computer or server (the database login) go in
// config/config.local.php. That file is NOT stored in git, so passwords never reach GitHub.
// Copy config/config.local.example.php to config/config.local.php and fill it in.
// See docs/DEPLOY_INFINITYFREE.md.
if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

// Every date and time uses Philippine time, so "today" is also correct before 8 AM.
date_default_timezone_set('Asia/Manila');

// PHP error messages are shown only on your own computer. On a public website they are hidden.
$is_local_server = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1', '::1'], true);
ini_set('display_errors', $is_local_server ? '1' : '0');

// CHANGE: Read local database settings from environment variables for XAMPP setup.
if (!defined('BASE_URL')) {
    define('BASE_URL', rtrim((string) (getenv('BASE_URL') ?: ''), '/'));
}
if (!defined('DB_HOST')) {
    define('DB_HOST', (string) (getenv('DB_HOST') ?: '127.0.0.1'));
}
if (!defined('DB_NAME')) {
    define('DB_NAME', (string) (getenv('DB_NAME') ?: 'lostfound'));
}
if (!defined('DB_USER')) {
    define('DB_USER', (string) (getenv('DB_USER') ?: 'root'));
}
if (!defined('DB_PASS')) {
    $db_password = getenv('DB_PASS');
    define('DB_PASS', $db_password === false ? '' : $db_password);
}
