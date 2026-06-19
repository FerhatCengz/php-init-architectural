<?php
/**
 * [API: Galeri Öğeleri Kaydetme]
 * 
 * Amaç: Şirkete ait "İçinden Kareler" galeri öğelerini Transaction ile günceller.
 * URL: POST /api/companies/save_gallery_items.php
 * 
 * Güvenlik Notu: 
 *   1. JWT yetkilendirmesi (COMPANY_UPDATE) gerektirir.
 *   2. Input verisi Array yapısında olmalıdır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CompanyGalleryItem.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../services/RoleManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// 1. Yetki Kontrolü
$user = AuthMiddleware::hasPermission(RoleManager::PERM_COMPANY_UPDATE);

// 2. Şirket ID'sini token'dan al (Trust No One)
$companyId = $user['context']['company_id'];

// 3. Payload doğrulama
$input = json_decode(file_get_contents('php://input'), true);

if (!isset($input['items']) || !is_array($input['items'])) {
    Response::error('Geçersiz istek: "items" dizisi bekleniyor.', 400);
}

$items = $input['items'];

try {
    $model = new CompanyGalleryItem();
    $model->saveItemsTransaction($companyId, $items);

    Response::success(null, 'Galeri başarıyla güncellendi.');

} catch (Exception $e) {
    error_log("[HATA] save_gallery_items: " . $e->getMessage());
    Response::error($e->getMessage(), 500);
}
