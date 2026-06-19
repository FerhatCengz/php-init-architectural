<?php
/**
 * Admin iş ilanı red endpoint'i.
 * Red nedeni zorunludur; feedback ana jobs tablosundan izole tabloda tutulur.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$admin = AuthMiddleware::requireAdminPermission('jobs.approve');

$input = getJsonInput();
$jobId = requireAdminJobId($input);
$reason = trim((string) ($input['reason'] ?? ''));

if ($reason === '') {
    Response::error('Red nedeni zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$job = getAdminJobById($db, $jobId);
$hasRejectedStatus = adminEnumColumnContainsValue($db, 'jobs', 'status', 'REDDEDILDI');
$safeReason = mb_substr($reason, 0, 500, 'UTF-8');

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

if (!$hasRejectedStatus) {
    Response::error('Red işlemi için admin jobs migration uygulanmalıdır.', 409);
}

requireModerationFeedbackTable($db);

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        UPDATE jobs
        SET
            status = 'REDDEDILDI',
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $jobId);
    $stmt->execute();

    upsertModerationFeedback($db, 'JOB', $jobId, $job['company_id'], $safeReason, $admin['id'] ?? null);

    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    throw $e;
}

Response::success([
    'id' => $jobId,
    'status' => 'REDDEDILDI',
    'rejectionReason' => $safeReason,
], 'İlan reddedildi.');
