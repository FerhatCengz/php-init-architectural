<?php
/**
 * Admin iş ilanı durum değiştirme endpoint'i.
 * Amaç: Yayındaki bir ilanı tekrar onay sürecine almak gibi tekil status değişikliklerini yönetir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('jobs.approve');

$input = getJsonInput();
$jobId = requireAdminJobId($input);
$nextStatus = strtoupper(trim((string) ($input['status'] ?? '')));
$allowedStatuses = ['YAYINDA', 'TASLAK', 'ARSIV', 'KAPANDI', 'ONAY_BEKLIYOR'];

if (!in_array($nextStatus, $allowedStatuses, true)) {
    Response::error('Geçersiz ilan durumu.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$job = getAdminJobById($db, $jobId);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

$publishDateUpdate = $nextStatus === 'YAYINDA'
    ? ', publish_date = COALESCE(publish_date, CURRENT_TIMESTAMP)'
    : '';

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        UPDATE jobs
        SET
            status = :status
            {$publishDateUpdate},
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $jobId);
    $stmt->bindValue(':status', $nextStatus);
    $stmt->execute();

    deleteModerationFeedback($db, 'JOB', $jobId);

    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    throw $e;
}

Response::success([
    'id' => $jobId,
    'status' => $nextStatus,
], 'İlan durumu güncellendi.');
