<?php
/**
 * [MODÜL: ETKİNLİK PIN SIRALAMA]
 * Amaç: Pinli etkinliklerin kendi iç sırasını güncellemek.
 * Method: POST
 * Body: { "event_ids": ["uuid-1", "uuid-2", ...] }
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = AuthMiddleware::hasPermission(RoleManager::PERM_EVENT_PIN_MANAGE);
$companyId = $user['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Bu işlem için şirket hesabı gereklidir.', 403);
}

$input = getJsonInput();
$eventIds = $input['event_ids'] ?? null;
$pinContextRaw = $input['pin_context'] ?? 'PANEL';

if (!is_array($eventIds) || empty($eventIds)) {
    Response::error('"event_ids" alanı boş olmayan dizi olmalıdır.', 400);
}

foreach ($eventIds as $eventId) {
    if (!is_string($eventId) || trim($eventId) === '') {
        Response::error('event_ids içindeki tüm değerler geçerli metin olmalıdır.', 400);
    }
}

$pinContext = strtoupper(trim((string) $pinContextRaw));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    Response::error('pin_context yalnızca PANEL veya VITRIN olabilir.', 400);
}

$eventModel = new Event();
$success = $eventModel->batchUpdatePinOrder($eventIds, $companyId, $pinContext);

if (!$success) {
    Response::error('Pin sıralaması güncellenemedi. Listeyi yenileyip tekrar deneyin.', 400);
}

Response::success(null, 'Pinli etkinlik sırası güncellendi.');
