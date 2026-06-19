<?php
/**
 * [MODÜL: TOPLU BAŞVURU SİLME]
 * Amaç: Birden fazla başvuruyu toplu olarak siler.
 * Güvenlik: JWT + Şirket izolasyonu (company_id filtresi)
 * 
 * Mühendislik Notu: Transaction ile atomik silme — ya hepsi ya hiçbiri.
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$scope = $input['scope'] ?? 'SELECTED';

// Toplu silme (Transaction model katmanında yönetilir)
$model = new Application();

try {
    $totalDeleted = $model->bulkDelete($scope, [
        'application_ids' => $input['application_ids'] ?? [],
        'filters' => $input['filters'] ?? [],
        'exclude_ids' => $input['exclude_ids'] ?? []
    ], $user['context']['company_id']);

    Logger::info("Toplu Başvuru Silme Başarılı (Scope: $scope): {$totalDeleted} adet başvuru silindi.");
    Response::success(['deleted_count' => $totalDeleted], "{$totalDeleted} başvuru başarıyla silindi.");

} catch (Exception $e) {
    Logger::error("Toplu Başvuru Silme Hatası: " . $e->getMessage());
    Response::error('Silme işlemi sırasında bir hata oluştu.', 500);
}
