<?php
/**
 * Admin iş ilanı onay endpoint'i.
 * Status değerini YAYINDA yapar ve yayın tarihi boşsa güncel zamanı yazar.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('jobs.approve');

$input = getJsonInput();
$jobId = requireAdminJobId($input);
$db = DbConnection::getInstance()->getConnection();
$job = getAdminJobById($db, $jobId);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        UPDATE jobs
        SET
            status = 'YAYINDA',
            publish_date = COALESCE(publish_date, CURRENT_TIMESTAMP),
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $jobId);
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
    'status' => 'YAYINDA',
], 'İlan onaylandı.');
