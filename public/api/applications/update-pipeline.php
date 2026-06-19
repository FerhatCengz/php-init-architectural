<?php
/**
 * [MODÜL: PIPELINE GÜNCELLEME (Kanban)]
 * Amaç: Kanban'da sürükle-bırak ile başvurunun pipeline'ını günceller.
 * Güvenlik: JWT + Şirket izolasyonu
 */

require_once __DIR__ . '/../common.php';
$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'application_id' => 'required',
    'pipeline_id' => 'required'
]);

$noteContent = trim((string)($input['note_content'] ?? ''));

// Yetki kontrolü (SQL bilgisi model katmanında)
$model = new Application();
$app = $model->verifyOwnership($valid['application_id'], $user['context']['company_id']);

if (!$app) {
    Response::error('Başvuru bulunamadı veya yetkiniz yok.', 404);
}

$pipelineModel = new Pipeline();
$pipeline = $pipelineModel->verifyOwnership($valid['pipeline_id'], $user['context']['company_id']);
if (!$pipeline || $pipeline['job_id'] !== $app['job_id']) {
    Response::error('Hedef aşama bu başvurunun ilanına ait değil.', 422);
}

try {
    // Güncelle (opsiyonel not ile birlikte atomik)
    if ($model->updatePipeline(
        $valid['application_id'],
        $valid['pipeline_id'],
        $noteContent !== '' ? ($user['id'] ?? null) : null,
        $noteContent !== '' ? $noteContent : null
    )) {
        Logger::info("Pipeline güncellendi: App {$valid['application_id']} -> Pipeline {$valid['pipeline_id']}" . ($noteContent !== '' ? " (with note)" : ""));
        Response::success(null, 'Başvuru durumu güncellendi.');
    } else {
        Response::error('Güncelleme başarısız.', 500);
    }
} catch (Throwable $e) {
    Logger::error('Pipeline güncelleme hatası: ' . $e->getMessage());
    Response::error('Aşama güncellenirken bir hata oluştu.', 500);
}
