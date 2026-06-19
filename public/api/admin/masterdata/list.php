<?php
/**
 * ============================================================================
 * MASTERDATA ADAY LİSTESİ PROXY API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/masterdata/list
 * Amaç     : MasterData API'sindeki /AllData/filter endpoint'ini proxy'ler.
 *             Kimlik bilgileri PHP tarafında tutulur; frontend doğrudan
 *             MasterData'ya erişmez (güvenlik prensibi).
 *
 * Güvenlik:
 *   - Admin JWT zorunludur (students.read yetkisi gerekir).
 *   - MasterData token'ı MasterDataTokenManager üzerinden alınır.
 *
 * Sorumluluk (SRP): Yalnızca parametreleri normalize eder, proxy atar
 *                   ve yanıtı ATS formatına dönüştürür.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../students/_helpers.php';
require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';

// Sadece GET isteği kabul edilir.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Admin JWT doğrulama; students.read yetkisi zorunlu.
AuthMiddleware::requireAdminPermission('students.read');

// ─── Parametre normalizasyonu ────────────────────────────────────────────────

$params = $_GET;

// Sayfalama: MasterData page/pageSize kullanır.
$limit    = isset($params['limit']) ? max(1, min(100, (int) $params['limit'])) : 25;
$page     = isset($params['page']) ? max(1, (int) $params['page']) : null;
$offset   = isset($params['offset']) ? max(0, (int) $params['offset']) : null;

// Offset varsa sayfa hesabı yapılır; yoksa page parametresi kullanılır.
if ($offset !== null) {
    $mdPage = (int) floor($offset / $limit) + 1;
} elseif ($page !== null) {
    $mdPage = $page;
} else {
    $mdPage = 1;
}

$keyword     = normalizeAdminStudentSearch((string) ($params['q'] ?? ''));
$sourceNames = normalizeAdminStudentFilterValues($params['sourceNames'] ?? []);
$universities = normalizeAdminStudentFilterValues($params['university'] ?? []);
$departments  = normalizeAdminStudentFilterValues($params['department'] ?? []);
$classes      = normalizeAdminStudentFilterValues($params['grade'] ?? []);
$createdAtStart = trim((string) ($params['createdAtStart'] ?? ''));
$createdAtEnd   = trim((string) ($params['createdAtEnd'] ?? ''));

// Sıralama: MasterData yalnızca basit alanları destekler.
$sortField = trim((string) ($params['sort'] ?? 'createdAt'));
$sortDir   = strtoupper(trim((string) ($params['dir'] ?? 'DESC')));
if (!in_array($sortDir, ['ASC', 'DESC'], true)) {
    $sortDir = 'DESC';
}

// ─── MasterData filter body oluştur ─────────────────────────────────────────

$filterBody = [
    'page'     => $mdPage,
    'pageSize' => $limit,
];

// Boş olmayan alanları ekle; MasterData boş array'leri filtre olarak yorumlar.
if ($keyword !== '')           $filterBody['keyword']       = $keyword;
if (!empty($sourceNames))      $filterBody['sourceNames']   = $sourceNames;
if (!empty($universities))     $filterBody['universities']  = $universities;
if (!empty($departments))      $filterBody['departments']   = $departments;
if (!empty($classes))          $filterBody['classes']       = $classes;
if ($createdAtStart !== '')    $filterBody['createdAtStart'] = $createdAtStart;
if ($createdAtEnd !== '')      $filterBody['createdAtEnd']   = $createdAtEnd;

// ─── MasterData API çağrısı ──────────────────────────────────────────────────

$token = '';
try {
    $token = MasterDataTokenManager::getToken();
} catch (RuntimeException $e) {
    error_log('[MasterData] Token alınamadı: ' . $e->getMessage());
    Response::error('MasterData kimlik doğrulaması başarısız.', 502);
    exit;
}

EnvLoader::load();
$baseUrl    = rtrim(EnvLoader::get('MASTERDATA_API_URL', ''), '/');
$filterUrl  = $baseUrl . '/AllData/filter';
$jsonPayload = json_encode($filterBody);

$ch = curl_init($filterUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $jsonPayload,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Bearer ' . $token,
    ],
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_TIMEOUT        => 15,
]);

$response  = curl_exec($ch);
$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);

if ($curlError) {
    error_log('[MasterData] cURL hatası: ' . $curlError);
    Response::error('MasterData bağlantı hatası.', 502);
}

if ($httpCode !== 200) {
    error_log("[MasterData] Beklenmeyen HTTP $httpCode: $response");
    Response::error("MasterData yanıt hatası: HTTP $httpCode", 502);
}

$mdData = json_decode($response, true);

// MasterData gerçek yanıt yapısı: { data: [...], isUniqueEmailCount: int }
// 'data' alanı aday listesini, 'isUniqueEmailCount' toplam eşsiz e-posta sayısını taşır.
if (!is_array($mdData) || !isset($mdData['data'])) {
    error_log('[MasterData] Geçersiz yanıt yapısı (HTTP ' . $httpCode . '): ' . substr($response, 0, 500));
    Response::error('MasterData geçersiz yanıt döndürdü.', 502);
}

// ─── MasterData → ATS format dönüşümü ───────────────────────────────────────
// MasterData alanları ATS AdminStudent arayüzüne eşlenir.
// Liskov Prensibi: AdminMasterDataCandidate, AdminStudentBase'i karşılar.

$items = array_map(static function (array $candidate): array {
    // MasterData 'class' alanı "2. Sınıf", "3" veya "Diğer" gibi çeşitli formatlarda gelir.
    // ATS tutarlılığı için yalnızca rakamı çıkarırız; bulunmazsa orijinal değeri koruruz.
    $rawClass = (string) ($candidate['class'] ?? '');
    preg_match('/\d+/', $rawClass, $classMatch);
    $grade = $classMatch[0] ?? $rawClass;

    return [
        'id'          => (string) ($candidate['id'] ?? ''),
        'source'      => 'masterdata',                         // Sabit kaynak etiketi
        'firstName'   => (string) ($candidate['name'] ?? ''),
        'lastName'    => (string) ($candidate['surname'] ?? ''),
        'email'       => (string) ($candidate['email'] ?? ''),
        'phone'       => (string) ($candidate['phone'] ?? ''),
        'gender'      => null,                                 // MasterData bu alanı taşımaz
        'university'  => (string) ($candidate['university'] ?? ''),
        'department'  => (string) ($candidate['department'] ?? ''),
        'grade'       => $grade,
        'sourceLabel' => (string) ($candidate['sourceName'] ?? ''),
        'createdAt'   => (string) ($candidate['createdAt'] ?? ''),
    ];
}, $mdData['data'] ?? []);

// MasterData toplam sayıyı isUniqueEmailCount alanında verir.
$totalCount = (int) ($mdData['isUniqueEmailCount'] ?? count($items));
$totalPages = $limit > 0 ? (int) ceil($totalCount / $limit) : 1;

// Yanıt yapısı AdminPaginatedData<AdminMasterDataCandidate> ile uyumlu.
Response::success([
    'items'      => $items,
    'pagination' => [
        'totalItems'  => $totalCount,
        'totalPages'  => $totalPages,
        'currentPage' => $mdPage,
        'perPage'     => $limit,
        'hasMore'     => $mdPage < $totalPages,
    ],
]);
