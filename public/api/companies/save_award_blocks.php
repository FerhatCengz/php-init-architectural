<?php
/**
 * [API: Ödül Blokları Kaydetme]
 * 
 * Amaç: Şirkete ait ödül bloklarını Transaction ile günceller (Siler + Ekler).
 * URL: POST /api/companies/save_award_blocks.php
 * 
 * Güvenlik Notu: 
 *   1. JWT yetkilendirmesi (COMPANY_UPDATE) gerektirir.
 *   2. Input verisi Array yapısında olmalı, format doğrulanmalıdır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CompanyAwardBlock.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../services/RoleManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// 1. Yetki Kontrolü (Sadece onaylı şirket hesabı)
$user = AuthMiddleware::hasPermission(RoleManager::PERM_COMPANY_UPDATE);

// 2. Şirket ID'sini al (Token'dan güvence altına alıyoruz — Trust No One)
$companyId = $user['context']['company_id'];

// 3. Payload doğrulama
$input = json_decode(file_get_contents('php://input'), true);

if (!isset($input['blocks']) || !is_array($input['blocks'])) {
    Response::error('Geçersiz istek: "blocks" dizisi bekleniyor.', 400);
}

$blocks = $input['blocks'];

try {
    $model = new CompanyAwardBlock();

    // Toplu kaydetme işlemi (Eskileri sil, yenileri ekle — ACID uyumlu)
    $model->saveBlocksTransaction($companyId, $blocks);

    Response::success(null, 'Ödül profiliniz başarıyla güncellendi.');

} catch (Exception $e) {
    error_log("[HATA] save_award_blocks: " . $e->getMessage());
    Response::error($e->getMessage(), 500);
}
