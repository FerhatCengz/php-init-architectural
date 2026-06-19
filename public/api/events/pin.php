<?php
/**
 * [MODÜL: ETKİNLİK PIN]
 * Amaç: Etkinliği sabitlemek veya sabitlemeyi kaldırmak.
 * Method: POST
 * Body: { "event_id": "uuid", "pinned": true|false }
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
$eventId = $input['event_id'] ?? null;
$pinnedRaw = $input['pinned'] ?? null;
$pinContextRaw = $input['pin_context'] ?? 'PANEL';

if (!$eventId || !is_string($eventId)) {
    Response::error('event_id zorunludur.', 400);
}

$isPinned = null;
if (is_bool($pinnedRaw)) {
    $isPinned = $pinnedRaw;
} elseif ($pinnedRaw === 1 || $pinnedRaw === '1') {
    $isPinned = true;
} elseif ($pinnedRaw === 0 || $pinnedRaw === '0') {
    $isPinned = false;
}

if ($isPinned === null) {
    Response::error('pinned alanı true/false olmalıdır.', 400);
}

$pinContext = strtoupper(trim((string) $pinContextRaw));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    Response::error('pin_context yalnızca PANEL veya VITRIN olabilir.', 400);
}

$eventModel = new Event();
$event = $eventModel->verifyOwnership($eventId, $companyId);
if (!$event) {
    Response::error('Etkinlik bulunamadı veya yetkiniz yok.', 404);
}

try {
    $result = $eventModel->setPinState($eventId, $companyId, $isPinned, $user['id'] ?? null, $pinContext);
    Response::success($result, $isPinned ? 'Etkinlik sabitlendi.' : 'Etkinlik sabitlemesi kaldırıldı.');
} catch (Throwable $e) {
    Logger::error('[EVENT_PIN] Hata: ' . $e->getMessage(), ['event_id' => $eventId, 'company_id' => $companyId]);
    Response::error('Pin işlemi sırasında bir hata oluştu.', 500);
}
