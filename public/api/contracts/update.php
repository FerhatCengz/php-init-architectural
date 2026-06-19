<?php
/**
 * [MODÜL: SÖZLEŞME GÜNCELLEME]
 * Amaç: Mevcut sözleşmeyi günceller (başlık, dosya, tip, zorunluluk, aktiflik).
 * Auth: Company (JWT zorunlu)
 * Method: POST
 * Querystring: ?id=UUID
 *
 * Mühendislik Notu (Güvenlik):
 *   Whitelist yaklaşımı: Sadece güncellenmesine izin verilen alanlar
 *   kabul edilir. company_id değiştirilemez.
 *
 * Body: { title?, type?, file_url?, is_required?, is_active? }
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = requireAuth();

if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

$companyId = $user['context']['company_id'];
$contractId = trim($_GET['id'] ?? '');

if (empty($contractId)) {
    Response::error('Sözleşme ID gereklidir. (?id=UUID)', 400);
}

// Sözleşmenin bu şirkete ait olduğunu doğrula
$contractModel = new CompanyContract();
$existing = $contractModel->entity_readById($contractId);

if (!$existing || $existing['company_id'] !== $companyId) {
    Response::error('Sözleşme bulunamadı veya bu şirkete ait değil.', 404);
}

$input = getJsonInput();

// Whitelist: Sadece izin verilen alanlar güncellenir
$allowedFields = ['title', 'type', 'file_url', 'is_required', 'is_active'];
$updateData = [];

foreach ($allowedFields as $field) {
    if (array_key_exists($field, $input)) {
        // Tip doğrulama
        if ($field === 'type' && !in_array($input[$field], ['job', 'event', 'both'], true)) {
            Response::error("Geçersiz sözleşme tipi. İzin verilenler: job, event, both", 400);
        }
        if (in_array($field, ['is_required', 'is_active'])) {
            $updateData[$field] = (int) $input[$field];
        } else {
            $updateData[$field] = $input[$field];
        }
    }
}

if (empty($updateData)) {
    Response::error('Güncellenecek alan bulunamadı.', 400);
}

$result = $contractModel->entity_update($contractId, $updateData);

if (!$result) {
    Response::error('Sözleşme güncellenemedi.', 500);
}

Logger::info("[SÖZLEŞME] Güncellendi. ID: {$contractId}, Şirket: {$companyId}, Alanlar: " . implode(', ', array_keys($updateData)));

Response::success(null, 'Sözleşme başarıyla güncellendi.');
