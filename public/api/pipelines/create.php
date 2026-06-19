<?php
/**
 * [MODÜL: PIPELINE OLUŞTURMA]
 * Amaç: İlana yeni pipeline (süreç aşaması) ekler.
 * Güvenlik: JWT + Şirket izolasyonu (Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_PIPELINES);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'job_id' => 'required',
    'name' => 'required|max:100',
    'color' => 'max:20',
    'type' => 'in:DEFAULT,CUSTOM,FINAL_POSITIVE,FINAL_NEGATIVE'
]);

// Yetki kontrolü: İlan bu şirkete mi ait?
$jobModel = new Job();
$job = $jobModel->entity_readById($valid['job_id']);

if (!$job || $job['company_id'] !== $user['context']['company_id']) {
    Response::error('Yetkisiz erişim.', 403);
}

// Pipeline oluştur (SQL bilgisi model katmanında)
$pipelineModel = new Pipeline();
$result = $pipelineModel->createPipeline([
    'job_id' => $valid['job_id'],
    'name' => $valid['name'],
    'color' => $valid['color'] ?? '#cbd5e1',
    'type' => $valid['type'] ?? 'CUSTOM'
]);

Response::success(
    $result,
    !empty($result['existing']) ? 'Aynı aşama zaten mevcut, mevcut kayıt kullanıldı.' : 'Pipeline oluşturuldu.',
    !empty($result['existing']) ? 200 : 201
);
