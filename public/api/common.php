<?php
// public/api/common.php

$__apiRequestStartedAt = microtime(true);

$toBool = static function ($value, bool $default = false): bool {
    if ($value === null || $value === false || $value === '') {
        return $default;
    }

    return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
};

$appEnv = getenv('APP_ENV');
if ($appEnv === false || $appEnv === '') {
    $appEnv = $_ENV['APP_ENV'] ?? 'production';
}

$appDebug = getenv('APP_DEBUG');
if ($appDebug === false) {
    $appDebug = $_ENV['APP_DEBUG'] ?? null;
}

$isDebug = $toBool($appDebug, strtolower((string) $appEnv) !== 'production');

// 1. Error Reporting
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', $isDebug ? '1' : '0');

// 2. Autoloader & Composer
// Mimar Notu: CORS bloğu .env'den okuyabilmesi için autoloader'dan SONRA gelmelidir.
// Sıra: autoload → EnvLoader → CORS headers
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    $isGoogleAliasWarning = (
        $severity === E_WARNING
        && strpos($file, '/vendor/google/apiclient/src/aliases.php') !== false
        && (
            strpos($message, 'Google\\Task\\Exception') !== false
            || strpos($message, 'Google\\Task\\Runner') !== false
        )
    );

    if ($isGoogleAliasWarning) {
        error_log("[Bootstrap Warning] {$message} in {$file}:{$line}");
        return true;
    }

    return false;
});
require_once __DIR__ . '/../vendor/autoload.php';
restore_error_handler();

if (!class_exists('Google\\Task\\Exception') || !class_exists('Google\\Task\\Runner')) {
    error_log('[Bootstrap Warning] google/apiclient Task classes missing. Run composer install/update on the server.');
}

// 3. Custom Autoloader (Models, Services, Helpers, DB)
spl_autoload_register(function (string $className) {
    $dirs = [
        __DIR__ . '/../db/',        // DbConnection, EnvLoader
        __DIR__ . '/../models/',
        __DIR__ . '/../services/',
        __DIR__ . '/../services/search/', // Global arama sağlayıcıları (Strategy)
        __DIR__ . '/../helpers/',
        __DIR__ . '/../middleware/'
    ];

    foreach ($dirs as $dir) {
        $file = $dir . $className . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

$envAppEnv = EnvLoader::get('APP_ENV', $appEnv);
$envAppDebug = EnvLoader::get('APP_DEBUG', null);
$isDebug = $toBool($envAppDebug, strtolower((string) $envAppEnv) !== 'production');
ini_set('display_errors', $isDebug ? '1' : '0');

// 4. CORS Headers — Whitelist bazlı (Wildcard güvenlik açığı önlendi)
// Mimar Notu: Access-Control-Allow-Origin: * tüm domainlere credential gönderme izni verir.
// ALLOWED_ORIGINS .env'den virgülle ayrılmış liste olarak okunur.
// Örn: ALLOWED_ORIGINS=https://kariyer.YOUTHLEARN.com,http://localhost:5173
$allowedOrigins = array_filter(
    array_map('trim', explode(',', EnvLoader::get('ALLOWED_ORIGINS', 'http://localhost,http://localhost:5173,http://localhost:3000')))
);
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (!empty($requestOrigin) && in_array($requestOrigin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$requestOrigin}");
    header("Vary: Origin");
    header("Access-Control-Allow-Credentials: true");
} else {
    // Bilinmeyen origin'e allow-origin verilmez — tarayıcı isteği bloklar (istenen davranış)
    header("Vary: Origin");
}

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// Preflight request (OPTIONS) kontrolü BURADA (Header'lar set edildikten sonra) OLMALIDIR
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 5. Global Error Handling
set_exception_handler(function (\Throwable $e) {
    Logger::error("Sistem Hatası: " . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ]);
    // Response class'ı henüz yüklenmemiş olabilir diye manuel json
    if (class_exists('Response')) {
        Response::error('Sunucu hatası oluştu. (Log ID: ' . time() . ')', 500);
    } else {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Critical Server Error']);
    }
    exit;
});

// 6. Yol Sabitleri — API bağlamında tüm dosyalara açık
// __DIR__ = public/api  →  dirname() = public/
if (!defined('PUBLIC_ROOT')) {
    define('PUBLIC_ROOT', dirname(__DIR__));
}
if (!defined('STORAGE_ROOT')) {
    define('STORAGE_ROOT', PUBLIC_ROOT . '/storage');
}

register_shutdown_function(static function () use ($__apiRequestStartedAt): void {
    $durationMs = (microtime(true) - $__apiRequestStartedAt) * 1000;
    $thresholdMs = (int) EnvLoader::get('SLOW_REQUEST_LOG_MS', 1000);

    if ($thresholdMs <= 0 || $durationMs < $thresholdMs) {
        return;
    }

    $statusCode = function_exists('http_response_code') ? http_response_code() : 0;
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');

    $context = [
        'method'      => $method,
        'uri'         => $uri,
        'status'      => $statusCode,
        'duration_ms' => round($durationMs, 2),
        'memory_mb'   => round(memory_get_peak_usage(true) / 1048576, 2),
    ];

    if (class_exists('Logger')) {
        Logger::warn('[SLOW_REQUEST]', $context);
        return;
    }

    error_log('[SLOW_REQUEST] ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
});

// 6. Helper Functions
/**
 * Request body'sinden JSON input okur.
 * Mimar Notu: Content-Length 0 veya body yoksa boş array döner — null güvensiz erişimi önler.
 */
function getJsonInput(): array
{
    return json_decode(file_get_contents('php://input'), true) ?? [];
}

// 7. Auth Helper
function requireAuth(): array
{
    return AuthMiddleware::authenticate();
}

// 8. Ownership Helper
/**
 * Verilen ilanın veya etkinliğin kimliği doğrulanmış şirkete ait olduğunu doğrular.
 * Sahiplik yoksa veya kayıt bulunamazsa 403 döner ve çalışmayı durdurur.
 *
 * Kullanım:
 *   $user = requireAuth();
 *   requireOwnership('job', $jobId, $user['context']['company_id']);
 *   requireOwnership('event', $eventId, $user['context']['company_id']);
 *
 * @param string $type     'job' | 'event' — doğrulanacak kayıt türü
 * @param string $entityId Doğrulanacak kaydın UUID'si
 * @param string $companyId JWT context'inden gelen şirket ID'si
 * @return array Kayıt satırı (en az id ve company_id içerir)
 */
function requireOwnership(string $type, string $entityId, string $companyId): array
{
    $tableMap = [
        'job'   => 'jobs',
        'event' => 'events',
    ];

    if (!isset($tableMap[$type])) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Geçersiz kayıt türü.']);
        exit;
    }

    $table = $tableMap[$type];
    $db = DbConnection::getInstance()->getConnection();

    $stmt = $db->prepare("SELECT id, company_id FROM {$table} WHERE id = :id LIMIT 1");
    $stmt->bindValue(':id', $entityId);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['company_id'] !== $companyId) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Bu kaynağa erişim yetkiniz yok.']);
        exit;
    }

    return $row;
}
