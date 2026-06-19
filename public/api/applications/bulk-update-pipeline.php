<?php
/**
 * [MODÜL: TOPLU PİPELINE GÜNCELLEME]
 * Amaç: Birden fazla başvurunun pipeline'ını toplu olarak günceller.
 * Güvenlik: JWT + Şirket izolasyonu + Pipeline yetki kontrolü
 * 
 * Mühendislik Notu: SELECTED ve ALL/UNSELECTED_GLOBAL scope'ları desteklenir.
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
    'pipeline_id' => 'required'
]);

$scope = $input['scope'] ?? 'SELECTED';

// Pipeline yetki kontrolü (SQL bilgisi model katmanında)
$pipelineModel = new Pipeline();
$pipeline = $pipelineModel->verifyOwnership($valid['pipeline_id'], $user['context']['company_id']);

if (!$pipeline) {
    Response::error('Pipeline bulunamadı veya yetkiniz yok.', 404);
}

// Toplu güncelleme (Transaction model katmanında yönetilir)
$model = new Application();

try {
    $totalUpdated = $model->bulkUpdatePipeline($scope, [
        'application_ids' => $input['application_ids'] ?? [],
        'pipeline_id' => $valid['pipeline_id'],
        'job_id' => $pipeline['job_id'],
        'filters' => $input['filters'] ?? [],
        'exclude_ids' => $input['exclude_ids'] ?? []
    ], $user['context']['company_id']);

    Logger::info("Toplu Pipeline Güncelleme Başarılı (Scope: $scope): {$totalUpdated} adet başvuru -> Pipeline {$valid['pipeline_id']}");
    Response::success(['updated_count' => $totalUpdated], "{$totalUpdated} başvuru başarıyla güncellendi.");

} catch (Exception $e) {
    Logger::error("Toplu Pipeline Güncelleme Hatası: " . $e->getMessage());
    Response::error('Güncelleme işlemi sırasında bir hata oluştu.', 500);
}
