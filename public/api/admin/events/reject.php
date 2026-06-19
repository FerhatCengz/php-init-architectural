<?php
/**
 * Admin etkinlik red endpoint'i.
 * Red nedeni zorunludur; feedback ana events tablosundan izole tabloda tutulur.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$admin = AuthMiddleware::requireAdminPermission('events.approve');

$input = getJsonInput();
$eventId = requireAdminEventId($input);
$reason = trim((string) ($input['reason'] ?? ''));

if ($reason === '') {
    Response::error('Red nedeni zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$event = getAdminEventById($db, $eventId);
$hasRejectedStatus = adminEventEnumColumnContainsValue($db, 'events', 'status', 'REDDEDILDI');
$safeReason = mb_substr($reason, 0, 500, 'UTF-8');

if (!$event) {
    Response::error('Etkinlik bulunamadı.', 404);
}

if (!$hasRejectedStatus) {
    Response::error('Red işlemi için admin events migration uygulanmalıdır.', 409);
}

requireEventModerationFeedbackTable($db);

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        UPDATE events
        SET
            status = 'REDDEDILDI',
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $eventId);
    $stmt->execute();

    upsertEventModerationFeedback($db, $eventId, $event['company_id'], $safeReason, $admin['id'] ?? null);

    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    throw $e;
}

Response::success([
    'id' => $eventId,
    'status' => 'REDDEDILDI',
    'rejectionReason' => $safeReason,
], 'Etkinlik reddedildi.');
