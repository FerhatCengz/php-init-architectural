<?php
/**
 * [MODÜL: SORU LİSTELEME]
 * Amaç: İlana ait başvuru sorularını sıralı olarak listeler.
 * Güvenlik: JWT + Şirket izolasyonu (Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$jobId = $_GET['job_id'] ?? null;
if (!$jobId) {
    Response::error('job_id parametresi gereklidir.', 400);
}

// Yetki kontrolü: İlan bu şirkete mi ait?
$jobModel = new Job();
$job = $jobModel->entity_readById($jobId);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

if ($job['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu ilanın sorularını görüntüleme yetkiniz yok.', 403);
}

// Soru listesi (SQL bilgisi model katmanında, JSON decode dahil)
$questionModel = new JobQuestion();
$questions = $questionModel->getByJobId($jobId);

Response::success($questions);
