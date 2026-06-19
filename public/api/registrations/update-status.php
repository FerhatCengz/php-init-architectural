<?php
/**
 * [MODÜL: KATILIM DURUMU GÜNCELLEME]
 * Amaç: Etkinlik katılım durumunu günceller (KAYITLI, KATILDI, KATILMADI, IPTAL).
 * Güvenlik: JWT + Şirket izolasyonu (Registration → Event ownership)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'registration_id' => 'required',
    'status' => 'required|in:KAYITLI,KATILDI,KATILMADI,IPTAL'
]);

// Yetki kontrolü (SQL bilgisi model katmanında)
$regModel = new EventRegistration();
$record = $regModel->verifyOwnership($valid['registration_id'], $user['context']['company_id']);

if (!$record) {
    Response::error('Kayıt bulunamadı veya yetkiniz yok.', 404);
}

// Durum güncelle
$regModel->updateStatus($valid['registration_id'], $valid['status']);

Response::success(['status' => $valid['status']], 'Katılım durumu güncellendi.');
