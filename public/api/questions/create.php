<?php
/**
 * [MODÜL: SORU OLUŞTURMA]
 * Amaç: İlana yeni başvuru sorusu ekler.
 * Güvenlik: JWT + Şirket izolasyonu (Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'job_id' => 'required',
    'text' => 'required|max:500',
    'type' => 'required|in:text,long_text,select,multiselect,radio,checkbox,video,file'
]);

// Yetki kontrolü: İlan bu şirkete mi ait?
$jobModel = new Job();
$job = $jobModel->entity_readById($valid['job_id']);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

if ($job['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu ilana soru ekleme yetkiniz yok.', 403);
}

// Soru oluştur (SQL bilgisi model katmanında)
$questionModel = new JobQuestion();
$result = $questionModel->createQuestion([
    'job_id' => $valid['job_id'],
    'text' => $valid['text'],
    'type' => $valid['type'],
    'options' => $input['options'] ?? null,
    'is_required' => $input['is_required'] ?? true
]);

Response::success($result, 'Soru oluşturuldu.', 201);
