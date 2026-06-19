<?php
/**
 * ============================================================================
 * MASTERDATA KAYNAK LİSTESİ PROXY API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/masterdata/sources
 * Amaç     : MasterData API'sindeki /AllData/sources endpoint'ini proxy'ler.
 *             Filtre sayfasındaki "Kaynak" dropdown'ı için kullanılır.
 *
 * Güvenlik:
 *   - Admin JWT zorunludur.
 *
 * Sorumluluk (SRP): Yalnızca kaynak listesini alır ve iletir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../students/_helpers.php';
require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('students.read');

// ─── MasterData token al ─────────────────────────────────────────────────────

try {
    $token = MasterDataTokenManager::getToken();
} catch (RuntimeException $e) {
    error_log('[MasterData] sources — token alınamadı: ' . $e->getMessage());
    Response::error('MasterData kimlik doğrulaması başarısız.', 502);
    exit;
}

// ─── MasterData /AllData/sources isteği ─────────────────────────────────────

EnvLoader::load();
$baseUrl    = rtrim(EnvLoader::get('MASTERDATA_API_URL', ''), '/');
$sourcesUrl = $baseUrl . '/AllData/sources';

$ch = curl_init($sourcesUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPGET        => true,
    CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Authorization: Bearer ' . $token,
    ],
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_TIMEOUT        => 10,
]);

$response  = curl_exec($ch);
$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);

if ($curlError) {
    error_log('[MasterData] sources cURL hatası: ' . $curlError);
    Response::error('MasterData bağlantı hatası.', 502);
}

if ($httpCode !== 200) {
    error_log("[MasterData] sources HTTP $httpCode: $response");
    Response::error("MasterData yanıt hatası: HTTP $httpCode", 502);
}

$sources = json_decode($response, true);
if (!is_array($sources)) {
    Response::error('MasterData geçersiz kaynak listesi döndürdü.', 502);
}

// MasterData zaten { name, count } formatında döner; doğrudan ilet.
Response::success($sources);
