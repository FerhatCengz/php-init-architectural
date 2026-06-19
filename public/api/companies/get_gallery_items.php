<?php
/**
 * [API: Galeri Öğeleri Getirme]
 * 
 * Amaç: Şirkete ait "İçinden Kareler" galeri öğelerini sıralı döndürür.
 * URL: GET /api/companies/get_gallery_items.php?company_id={id}
 * 
 * Güvenlik Notu: Profil görüntüleme anonim kullanıcılara açıktır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CompanyGalleryItem.php';
require_once __DIR__ . '/../../helpers/CdnUrlHelper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $_GET['company_id'] ?? null;

if (!$companyId) {
    Response::error('company_id parametresi zorunludur.', 400);
}

try {
    $model = new CompanyGalleryItem();
    $items = $model->getByCompanyId($companyId);

    // snake_case → camelCase dönüşümü
    $formatted = array_map(function ($row) {
        return [
            'id' => $row['id'],
            'title' => $row['title'],
            'description' => $row['description'],
            'imageUrl' => $row['image_url'],
            'order' => (int) $row['order_index']
        ];
    }, $items);

    Response::success($formatted);

} catch (Exception $e) {
    error_log("[HATA] Galeri öğeleri getirilemedi: " . $e->getMessage());
    Response::error('İçerik yüklenirken bir sorun oluştu.', 500);
}
