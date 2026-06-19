<?php
/**
 * [MODÜL: TOPLU FAVORİ TOGGLE]
 * Amaç: Birden fazla başvurunun favori durumunu tersine çevirir.
 * Güvenlik: JWT + Şirket izolasyonu
 * 
 * Mühendislik Notu: SQL'de `is_favorite = NOT is_favorite` mantığı kullanılır.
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

// Toplu favori toggle (Transaction model katmanında yönetilir)
$model = new Application();

try {
    $totalUpdated = $model->bulkToggleFavorite($scope, [
        'application_ids' => $input['application_ids'] ?? [],
        'filters' => $input['filters'] ?? [],
        'exclude_ids' => $input['exclude_ids'] ?? []
    ], $user['context']['company_id']);

    Logger::info("Toplu Favori Toggle Başarılı (Scope: $scope): {$totalUpdated} adet başvuru.");
    Response::success(['updated_count' => $totalUpdated], "{$totalUpdated} başvuru favori durumu başarıyla güncellendi.");

} catch (Exception $e) {
    Logger::error("Toplu Favori Toggle Hatası: " . $e->getMessage());
    Response::error('İşlem sırasında bir hata oluştu.', 500);
}
