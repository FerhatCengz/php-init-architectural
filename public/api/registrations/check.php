<?php
/**
 * [MODÜL: ETKİNLİK DURUM SORGULAMA]
 * Amaç: Adayın bir etkinliğe kayıtlı olup olmadığını (is_registered) kontrol eder.
 * Güvenlik: JWT ile kimlik tespiti.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// 1. JWT Doğrulaması (Aday kimliği güvenli kanaldan çekilir)
$user = requireAuth(['candidate']);
$candidateId = $user['id'];

// 2. Parametre Kontrolü
$eventId = $_GET['event_id'] ?? null;
if (!$eventId) {
    Response::error('Lütfen etkinliği belirtin (event_id zorunludur).', 400);
}

// 3. Veritabanı Sorgusu
require_once __DIR__ . '/../../models/EventRegistration.php';
$regModel = new EventRegistration();

$isRegistered = $regModel->hasRegistration($eventId, $candidateId);

// 4. Yanıt
Response::success([
    'is_registered' => $isRegistered
], 'Sorgulama başarılı.', 200);
