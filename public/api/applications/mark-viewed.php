<?php
/**
 * [MODÜL: BAŞVURU GÖRÜNTÜLEME İŞARETLEME]
 * Amaç: Başvuruyu görüntülendi olarak işaretler.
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
    Response::error('Yetkisiz işlem.', 403);
}

$model->markViewed($valid['application_id']);

Response::success(['is_viewed' => true], 'Başvuru görüntülendi olarak işaretlendi.');
