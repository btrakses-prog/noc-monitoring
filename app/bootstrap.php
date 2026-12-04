<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
$app = require BASE_PATH . '/config/app.php';
date_default_timezone_set($app['timezone']);
if (is_file(BASE_PATH . '/storage/installed.lock')) {
    $dbConfigFile = BASE_PATH . '/storage/database.php';
    $keyFile = BASE_PATH . '/storage/app.key';
    if (is_file($dbConfigFile) && is_file($keyFile)) {
        $dbConfig = require $dbConfigFile;
        define('APP_KEY', trim(file_get_contents($keyFile)));
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'], $dbConfig['port'], $dbConfig['database'], $dbConfig['charset']);
        $pdo = new PDO($dsn, $dbConfig['username'], $dbConfig['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name($app['session_name']);
    session_start();
}
function e(?string $value): string { return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8'); }
function url(string $path=''): string {
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    if (str_ends_with($base, '/public')) $base = substr($base, 0, -7);
    return ($base === '' ? '' : $base) . '/' . ltrim($path, '/');
}
function require_login(): void {
    if (empty($_SESSION['user_id'])) { header('Location: ' . url('login.php')); exit; }
}

function require_api_login(): void {
    if (empty($_SESSION['user_id'])) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok'=>false, 'error'=>'Sesi login telah berakhir. Silakan login kembali.'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }
    // Critical: PHP file sessions are locked until closed. Release immediately
    // so dashboard, PPPoE and traffic polling do not serialize each other.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419); exit('Invalid CSRF token');
    }
}
function encrypt_secret(string $plain): string {
    $key = hash('sha256', APP_KEY, true);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $cipher);
}
function decrypt_secret(?string $value): string {
    if (!$value) return '';
    $raw = base64_decode($value, true);
    if ($raw === false || strlen($raw) < 28) return '';
    $key = hash('sha256', APP_KEY, true);
    return (string) openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16));
}
