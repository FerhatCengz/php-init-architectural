<?php
/**
 * [MODÜL: PIPELINE SİLME]
 * Amaç: Boş pipeline'ları siler. Varsayılan (DEFAULT) pipeline'lar silinemez.
 * Güvenlik: JWT + Şirket izolasyonu + İş kuralı kontrolleri
 * 
 * Mühendislik Notu:
 *   İçinde aday bulunan pipeline silinemez — önce adayların taşınması gerekir.
 *   Bu kural, veri kaybını önlemek için uygulama katmanında zorlanır.
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_PIPELINES);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

// Yetki kontrolü: Pipeline bu şirkete mi ait?
$pipelineModel = new Pipeline();
$pipeline = $pipelineModel->verifyOwnership($id, $user['context']['company_id']);

if (!$pipeline) {
    Response::error('Pipeline bulunamadı veya yetkiniz yok.', 404);
}

// İş Kuralı: Varsayılan pipeline'lar silinemez
if ($pipeline['type'] === 'DEFAULT') {
    Response::error('Varsayılan pipeline silinemez.', 400);
}

// İş Kuralı: İçinde aday var mı?
$count = $pipelineModel->countApplications($id);
if ($count > 0) {
    Response::error("Bu pipeline'da {$count} aday bulunuyor. Önce adayları taşıyın.", 400);
}

// Silme işlemi (SQL bilgisi model katmanında)
$pipelineModel->deletePipeline($id);

Response::success(null, 'Pipeline silindi.');
