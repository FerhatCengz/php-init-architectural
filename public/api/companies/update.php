<?php
// public/api/companies/update.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

// Yetki: Sadece OWNER veya ADMIN kendi şirketini güncelleyebilir
// Yetki: RoleManager ile İzin Kontrolü
$user = AuthMiddleware::hasPermission(RoleManager::PERM_COMPANY_UPDATE);

$input = getJsonInput();
$model = new Company();

$companyId = $user['context']['company_id'];

// Sahiplik kontrolü (Token'daki şirketi güncelliyoruz, başkasınınkini değil)
$existing = $model->entity_readById($companyId);
if (!$existing) {
    Response::error('Şirket bulunamadı.', 404);
}

// Güvenlik: Güncellenebilir alanlar (Hassas alanlar dışarıda)
$allowedFields = ['name', 'slug', 'logo_url', 'cover_image_url', 'website', 'sector', 'employee_count_range', 'about', 'address', 'address_iframe', 'socials'];
$updateData = array_intersect_key($input, array_flip($allowedFields));

// Metin Sanitizasyonu — address düz metin, HTMLPurifier gereksiz
if (isset($updateData['address'])) {
    $updateData['address'] = strip_tags(trim($updateData['address']));
}

// Iframe güvenlik doğrulaması: Sadece Google Maps embed'leri kabul et
if (isset($updateData['address_iframe']) && !empty($updateData['address_iframe'])) {
    $trimmed = trim($updateData['address_iframe']);
    if (strpos($trimmed, '<iframe') !== 0 || !preg_match('/google\.com\/maps/', $trimmed)) {
        Response::error('Geçersiz iframe kodu sağlandı. Sadece Google Maps Embed kodu kabul edilir.', 400);
    }
}

if (empty($updateData)) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

// socials JSON olarak saklanacaksa encode et
if (isset($updateData['socials']) && is_array($updateData['socials'])) {
    $updateData['socials'] = json_encode($updateData['socials'], JSON_UNESCAPED_UNICODE);
}

if ($model->entity_update($companyId, $updateData)) {
    Response::success(null, 'Şirket bilgileri güncellendi.');
} else {
    Response::error('Güncelleme başarısız.', 500);
}
