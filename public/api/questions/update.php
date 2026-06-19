<?php
/**
 * [MODÜL: SORU GÜNCELLEME]
 * Amaç: Mevcut başvuru sorusunu günceller (metin, tip, seçenekler, zorunluluk, sıra).
 * Güvenlik: JWT + Şirket izolasyonu (Question → Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

$input = getJsonInput();

// Yetki kontrolü: Soru bu şirkete mi ait?
$questionModel = new JobQuestion();
$record = $questionModel->verifyOwnership($id, $user['context']['company_id']);

if (!$record) {
    Response::error('Soru bulunamadı veya yetkiniz yok.', 404);
}

// Güncelleme (SQL bilgisi model katmanında)
$updated = $questionModel->updateQuestion($id, $input);

if (!$updated) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

Response::success(null, 'Soru güncellendi.');
