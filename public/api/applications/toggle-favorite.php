<?php
/**
 * [MODÜL: FAVORİ TOGGLE]
 * Amaç: Adayı favorilere ekler veya çıkarır.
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
    'application_id' => 'required'
]);

// Yetki kontrolü (SQL bilgisi model katmanında)
$model = new Application();
$app = $model->verifyOwnership($valid['application_id'], $user['context']['company_id']);

if (!$app) {
    Response::error('Başvuru bulunamadı veya yetkiniz yok.', 404);
}

// Toggle: Mevcut durumu tersine çevir
$newStatus = !$app['is_favorite'];

if ($model->toggleFavorite($valid['application_id'], $newStatus)) {
    $statusText = $newStatus ? 'eklendi' : 'çıkarıldı';
    Logger::info("Favori {$statusText}: App {$valid['application_id']}");
    Response::success(['is_favorite' => $newStatus], "Aday favorilerden {$statusText}.");
} else {
    Response::error('İşlem başarısız.', 500);
}
