<?php
/**
 * [MODÜL: ETKİNLİK DEMOGRAFİK İSTATİSTİKLER]
 * Amaç: Etkinlik katılımcılarının demografik dağılımını döner.
 * Güvenlik: JWT + Şirket izolasyonu
 * 
 * Mühendislik Notu: Üniversite, bölüm, sınıf ve cinsiyet bazında
 * istatistikler hesaplanır. Tarih filtreleme desteklenir.
 */

require_once __DIR__ . '/../../common.php';

$user = requireAuth();

$eventId = $_GET['event_id'] ?? null;
if (!$eventId) {
    Response::error('Event ID gerekli', 400);
}

// Yetki kontrolü (SQL bilgisi model katmanında)
$eventModel = new Event();
$event = $eventModel->verifyOwnership($eventId, $user['context']['company_id']);

if (!$event) {
    Response::error('Yetkisiz erişim', 403);
}

// Demografik istatistikler (SQL bilgisi model katmanında)
$regModel = new EventRegistration();

try {
    $result = $regModel->getDemographics($eventId, [
        'range' => $_GET['range'] ?? null,
        'start_date' => $_GET['start_date'] ?? null,
        'end_date' => $_GET['end_date'] ?? null,
        'days' => $_GET['days'] ?? null
    ]);

    Response::success($result);

} catch (Exception $e) {
    error_log($e->getMessage());
    Response::error('İstatistik hatası', 500);
}