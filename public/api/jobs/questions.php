<?php
/**
 * [MODÜL: İLAN SORULARI GETİRME]
 * Amaç: Adayın bir ilana başvuracağı zaman karşına çıkacak ön eleme sorularını getirir.
 * Güvenlik: Public (Token gerekmez). Aday/ziyaretçi soruları görebilir. Form gönderimi sırasında asıl token kontrolü create.php'de yapılır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/JobQuestion.php';
require_once __DIR__ . '/../../models/Job.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Sadece GET metoduna izin verilir.', 405);
}

if (!isset($_GET['job_id']) || empty(trim($_GET['job_id']))) {
    Response::error('Eksik parametre: job_id zorunludur.', 400);
}

$jobId = trim($_GET['job_id']);

// 1. İş ilanının aktifliğinin teyidi
$jobModel = new Job();
$job = $jobModel->entity_readById($jobId);

if (!$job || $job['status'] !== 'YAYINDA') {
    Response::error('İlan bulunamadı veya şu anda başvuruya kapalı.', 404);
}

// 2. İlana ait soruları listeleme (Sıralı)
$questionModel = new JobQuestion();
$questions = $questionModel->getByJobId($jobId);

// JSON alanlarını doğru formata dönüştür (String olarak gelmesini engelle)
foreach ($questions as &$question) {
    if (!empty($question['options']) && is_string($question['options'])) {
        $decoded = json_decode($question['options'], true);
        $question['options'] = json_last_error() === JSON_ERROR_NONE ? $decoded : $question['options'];
    }
    // Tür dönüşümleri
    $question['is_required'] = (bool) $question['is_required'];
    $question['order_index'] = (int) $question['order_index'];
}
unset($question); // Referansı temizle

Response::success([
    'job_id' => $jobId,
    'total_questions' => count($questions),
    'questions' => $questions
]);
