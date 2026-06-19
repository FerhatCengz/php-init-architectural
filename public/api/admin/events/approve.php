<?php
/**
 * Admin etkinlik onay endpoint'i.
 * Status değerini YAYINDA yapar.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('events.approve');

$input = getJsonInput();
$eventId = requireAdminEventId($input);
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
            status = 'YAYINDA',
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $eventId);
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
    'status' => 'YAYINDA',
], 'Etkinlik onaylandı.');
