<?php
/**
 * [MODÜL: BAŞVURU ID FİLTRELEME]
 * Amaç: Mevcut filtrelere göre SADECE başvuru ID'lerini döndürür (Toplu işlemler için).
 * Güvenlik: JWT + Şirket izolasyonu
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$jobId = $_GET['job_id'] ?? null;
if (empty($jobId)) {
    Response::error('job_id parametresi gereklidir.', 400);
}

requireOwnership('job', $jobId, $user['context']['company_id']);

// ID listesi (SQL bilgisi model katmanında)
$model = new Application();
$ids = $model->fetchFilteredIds($jobId, $_GET);

Response::success([
    'ids' => $ids,
    'total' => count($ids)
]);
