<?php
/**
 * [MODÜL: SORU SİLME]
 * Amaç: Başvuru sorusunu siler.
 * Güvenlik: JWT + Şirket izolasyonu (Question → Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

// Yetki kontrolü: Soru bu şirkete mi ait?
$questionModel = new JobQuestion();
$record = $questionModel->verifyOwnership($id, $user['context']['company_id']);

if (!$record) {
    Response::error('Soru bulunamadı veya yetkiniz yok.', 404);
}

// Silme işlemi (SQL bilgisi model katmanında)
$questionModel->deleteQuestion($id);

Response::success(null, 'Soru silindi.');
