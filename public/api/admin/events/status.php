<?php
/**
 * Admin etkinlik durum değiştirme endpoint'i.
 * Amaç: Yayındaki bir etkinliği tekrar onay sürecine almak gibi tekil status değişikliklerini yönetir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('events.approve');

$input = getJsonInput();
$eventId = requireAdminEventId($input);
$nextStatus = strtoupper(trim((string) ($input['status'] ?? '')));
$allowedStatuses = ['YAYINDA', 'TASLAK', 'GECMIS', 'IPTAL', 'ONAY_BEKLIYOR'];

if (!in_array($nextStatus, $allowedStatuses, true)) {
    Response::error('Geçersiz etkinlik durumu.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$event = getAdminEventById($db, $eventId);

if (!$event) {
    Response::error('Etkinlik bulunamadı.', 404);
}

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        UPDATE events
        SET
            status = :status,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $eventId);
    $stmt->bindValue(':status', $nextStatus);
    $stmt->execute();

    deleteEventModerationFeedback($db, $eventId);

    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    throw $e;
}

Response::success([
    'id' => $eventId,
    'status' => $nextStatus,
], 'Etkinlik durumu güncellendi.');
