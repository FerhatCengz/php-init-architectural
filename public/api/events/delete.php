<?php
/**
 * [MODÜL: ETKİNLİK SİLME]
 * Amaç: Etkinliği siler.
 * Güvenlik: JWT + Etkinlik yönetimi izni + Şirket izolasyonu
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_EVENT_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

// Yetki kontrolü (SQL bilgisi model katmanında)
$eventModel = new Event();
$event = $eventModel->verifyOwnership($id, $user['context']['company_id']);

if (!$event) {
    Response::error('Etkinlik bulunamadı veya yetkiniz yok.', 404);
}

$eventModel->deleteEvent($id);

Response::success(null, 'Etkinlik silindi.');
