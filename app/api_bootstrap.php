<?php
declare(strict_types=1);

// API requests must never leak PHP notices/HTML into JSON responses.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
$nocApiBaseBufferLevel = ob_get_level();
$GLOBALS['NOC_API_BASE_BUFFER_LEVEL'] = $nocApiBaseBufferLevel;
ob_start();

// Convert fatal runtime errors in API requests to a JSON response instead of
// allowing the web server to return an HTML 500 page to fetch() callers.
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!$error || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
    $baseLevel = (int)($GLOBALS['NOC_API_BASE_BUFFER_LEVEL'] ?? 0);
    while (ob_get_level() > $baseLevel) @ob_end_clean();
    error_log('[NOC API FATAL] ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    echo json_encode(['ok'=>false, 'error'=>'Kesalahan fatal saat memproses API. Periksa PHP error log untuk detail.'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
});

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $error): void {
    $baseLevel = (int)($GLOBALS['NOC_API_BASE_BUFFER_LEVEL'] ?? 0);
    while (ob_get_level() > $baseLevel) ob_end_clean();
    error_log('[NOC API] ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine());
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok'=>false, 'error'=>'Terjadi kesalahan pada server API. Periksa log aplikasi.'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
});

require_once __DIR__ . '/bootstrap.php';
require_api_login();

// Discard only output produced during bootstrap. The session is now unlocked,
// so independent AJAX requests from this browser can run concurrently.
while (ob_get_level() > $nocApiBaseBufferLevel) ob_end_clean();
