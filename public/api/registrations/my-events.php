<?php
/**
 * [MODÜL: ADAY ETKİNLİK LİSTELEME]
 * Amaç: Adayın, kayıt olduğu etkinlikleri (Event) sayfalama ve filtrelerle listeler.
 * Güvensizlik Önlemi: Sorgu dışarıdan alınan bir candidate_id ile değil, JWT token loginiyle elde edilen ID ($user['id']) ile yapılır.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// 1. JWT Doğrulaması (Sadece 'candidate' rolü erişebilir)
$user = requireAuth(['candidate']);
$candidateId = $user['id'];

// 2. Girdi ve Filtre Parametreleri
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
$offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
$q = isset($_GET['q']) ? trim((string)$_GET['q']) : null;

$limit = max(1, min($limit, 100));
$offset = max(0, $offset);
$q = $q === '' ? null : $q;

$sortMap = [
    'start_date' => 'e.start_date',
    'e.start_date' => 'e.start_date',
    'registered_at' => 'r.registered_at',
    'r.registered_at' => 'r.registered_at',
    'event_title' => 'e.title',
    'e.title' => 'e.title',
    'company_name' => 'c.name',
    'c.name' => 'c.name'
];

$sortInput = $_GET['sort'] ?? 'e.start_date';
$sort = $sortMap[$sortInput] ?? 'e.start_date';

$dir = strtoupper((string)($_GET['dir'] ?? 'ASC'));
$dir = in_array($dir, ['ASC', 'DESC'], true) ? $dir : 'ASC';

$params = [
    'limit' => $limit,
    'offset' => $offset,
    'q' => $q,
    'sort' => $sort,
    'dir' => $dir
];

// 3. Veritabanı Sorgusu
require_once __DIR__ . '/../../models/EventRegistration.php';
$regModel = new EventRegistration();

try {
    $result = $regModel->getCandidateEvents($candidateId, $params);

    // 4. Yanıt
    Response::success([
        'events' => $result['data'],
        'pagination' => [
            'total' => $result['meta']['total'] ?? 0,
            'limit' => $params['limit'],
            'offset' => $params['offset']
        ]
    ], 'Kayıtlı olduğunuz etkinlikler başarıyla listelendi.', 200);

} catch (\Exception $e) {
    error_log("[HATA] Aday Etkinlik Listesi: " . $e->getMessage());
    Response::error('Etkinlikler listelenirken bir hata oluştu.', 500);
}
