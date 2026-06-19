<?php
/**
 * [MODÜL: BAŞVURU PUAN GÜNCELLEME]
 * Amaç: Adayın başvuru puanını (1-5 yıldız) günceller.
 * Güvenlik: JWT + Şirket izolasyonu (Application → Job ownership)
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
    'rating' => 'required|numeric|min:0|max:5'
]);

// Yetki kontrolü (SQL bilgisi model katmanında)
$model = new Application();
$app = $model->verifyOwnership($valid['application_id'], $user['context']['company_id']);

if (!$app) {
    Response::error('Başvuru bulunamadı veya yetkiniz yok.', 404);
}

// Güncelle
if ($model->updateRating($valid['application_id'], (int) $valid['rating'])) {
    Logger::info("Rating güncellendi: App {$valid['application_id']} -> {$valid['rating']} yıldız");
    Response::success(['rating' => (int) $valid['rating']], 'Puan güncellendi.');
} else {
    Response::error('Güncelleme başarısız.', 500);
}
