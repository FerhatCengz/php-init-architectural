<?php
/**
 * [MODÜL: İLANDAN PIPELINE ŞABLON OLUŞTURMA]
 * Amaç: Mevcut bir ilanın pipeline aşamalarını yeni bir şablon olarak kaydeder.
 * Güvenlik: JWT + İlan yönetimi izni + İlan sahipliği kontrolü
 * 
 * API: POST /api/pipeline-templates/create-from-job
 * 
 * Body:
 * {
 *   "job_id": "UUID",
 *   "name": "Staj Sürecim",
 *   "description": "2026 yaz stajı için kullandığım süreç"  // Opsiyonel
 * }
 * 
 * Mimar Notu: İlandaki pipeline'lar kopyalanır — referans tutulmaz.
 *   Şablon bağımsız bir varlık olarak yaşar. İlandaki pipeline'lar
 *   değişse bile şablon etkilenmez.
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'job_id'      => 'required',
    'name'        => 'required|max:150',
    'description' => 'max:1000'
]);

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$userId = $user['id'] ?? null;
if (!$userId) {
    Response::error('Kullanıcı kimliği doğrulanamadı.', 403);
}

// İlan sahipliği kontrolü
$jobModel = new Job();
$job = $jobModel->entity_readById($valid['job_id']);

if (!$job || $job['company_id'] !== $companyId) {
    Response::error('İlan bulunamadı veya bu şirkete ait değil.', 403);
}

try {
    $templateModel = new PipelineTemplate();
    $result = $templateModel->createFromJob(
        $valid['job_id'],
        $companyId,
        $valid['name'],
        $userId,
        $valid['description'] ?? null
    );

    // stage_count bilgisini de döndür
    $pipelineModel = new Pipeline();
    $pipelines = $pipelineModel->getByJobId($valid['job_id']);
    $result['stage_count'] = count($pipelines);

    Response::success($result, 'İlandan pipeline şablonu başarıyla oluşturuldu.', 201);

} catch (\InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (\Exception $e) {
    error_log("[KRİTİK_HATA] İlandan şablon oluşturma başarısız: " . $e->getMessage());
    Response::error('Şablon oluşturulurken bir hata oluştu.', 500);
}
