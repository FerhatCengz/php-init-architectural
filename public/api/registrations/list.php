<?php
/**
 * [MODÜL: ETKİNLİK KATILIMCI LİSTESİ]
 * Amaç: Etkinlik katılımcılarını filtreli ve sayfalı listeler.
 * Güvenlik: JWT + Şirket izolasyonu (Event ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$eventId = $_GET['event_id'] ?? null;
if (!$eventId) {
    Response::error('event_id parametresi gereklidir.', 400);
}

// Yetki kontrolü (SQL bilgisi model katmanında)
$eventModel = new Event();
$event = $eventModel->verifyOwnership($eventId, $user['context']['company_id']);

if (!$event) {
    Response::error('Etkinlik bulunamadı veya yetkiniz yok.', 404);
}

// Katılımcı listesi (filtreler + sayfalama model katmanında)
$regModel = new EventRegistration();
$result = $regModel->listByEvent($eventId, $_GET);

Response::success($result);
