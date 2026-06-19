<?php

/**
 * [MODÜL: ADAY BAŞVURU LİSTELEME]
 * Amaç: Adayın, kendi yaptığı ilan başvurularını sayfalama ve filtrelerle ("Aktif", "Geçmiş", "Tümü") listeler.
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
$statusFilter = $_GET['status_filter'] ?? null;
$q = isset($_GET['q']) ? trim((string)$_GET['q']) : null;

$limit = max(1, min($limit, 100));
$offset = max(0, $offset);
$q = $q === '' ? null : $q;
$statusFilter = in_array($statusFilter, ['active', 'past'], true) ? $statusFilter : null;

$sortMap = [
    'created_at' => 'a.created_at',
    'a.created_at' => 'a.created_at',
    'updated_at' => 'a.updated_at',
    'a.updated_at' => 'a.updated_at',
    'job_title' => 'j.title',
    'j.title' => 'j.title',
    'company_name' => 'comp.name',
    'comp.name' => 'comp.name',
    'job_status' => 'j.status',
    'j.status' => 'j.status'
];

$sortInput = $_GET['sort'] ?? 'a.created_at';
$sort = $sortMap[$sortInput] ?? 'a.created_at';

$dir = strtoupper((string)($_GET['dir'] ?? 'ASC'));
$dir = in_array($dir, ['ASC', 'DESC'], true) ? $dir : 'ASC';

$params = [
    'limit' => $limit,
    'offset' => $offset,
    'status_filter' => $statusFilter,
    'q' => $q,
    'sort' => $sort,
    'dir' => $dir
];

// 3. Veritabanı Sorgusu
require_once __DIR__ . '/../../models/Application.php';
$appModel = new Application();

try {
    $result = $appModel->getCandidateApplications($candidateId, $params);

    // Müşteri İsteği: Adayı ilgilendirmeyen iç prosedür (pipeline) verilerini gizle
    $applications = array_map(function ($app) {
        unset($app['pipeline_name'], $app['pipeline_type'], $app['pipeline_color']);
        return $app;
    }, $result['data']);

    // 4. Yanıt (totalCount hatası meta.total ile çözüldü)
    Response::success([
        'applications' => $applications,
        'pagination' => [
            'total' => $result['meta']['total'] ?? 0,
            'limit' => $params['limit'],
            'offset' => $params['offset']
        ]
    ], 'Başvurular başarıyla listelendi.', 200);

}
catch (\Exception $e) {
    error_log("[HATA] Aday Başvuru Listesi: " . $e->getMessage());
    Response::error('Başvurular listelenirken bir hata oluştu.', 500);
}