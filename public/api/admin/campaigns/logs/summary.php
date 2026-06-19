<?php
/**
 * GET /api/admin/campaigns/logs/summary?campaign_id=123
 */

require_once __DIR__ . '/_log_helpers.php';

campaignLogsRequireGet();
// Log özeti kampanya detayının salt-okuma parçasıdır; gönderim izni gerektirmez.
AuthMiddleware::requireAdminPermission('campaigns.read');

$campaignId = campaignLogsCampaignId();
$db = DbConnection::getInstance()->getConnection();
$campaign = campaignLogsFetchCampaign($db, $campaignId);
$logPath = campaignLogsSafePath($campaign['log_file_path'] ?? null);

$batchStmt = $db->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) AS processing,
        SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done,
        SUM(CASE WHEN status = 'failed' OR fail_count > 0 OR (error_msg IS NOT NULL AND error_msg <> '') THEN 1 ELSE 0 END) AS failed,
        SUM(CASE WHEN status = 'pending' AND retry_count > 0 THEN 1 ELSE 0 END) AS retrying
    FROM campaign_batches
    WHERE campaign_id = :campaign_id
");
$batchStmt->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
$batchStmt->execute();
$batchStats = $batchStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$workerStmt = $db->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'running' THEN 1 ELSE 0 END) AS running,
        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
        SUM(CASE WHEN status = 'stale' THEN 1 ELSE 0 END) AS stale
    FROM worker_runs
    WHERE campaign_id = :campaign_id
");
$workerStmt->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
$workerStmt->execute();
$workerStats = $workerStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$lastErrorStmt = $db->prepare("
    SELECT error_msg
    FROM campaign_batches
    WHERE campaign_id = :campaign_id
      AND error_msg IS NOT NULL
      AND error_msg <> ''
    ORDER BY id DESC
    LIMIT 1
");
$lastErrorStmt->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
$lastErrorStmt->execute();
$lastError = $lastErrorStmt->fetchColumn();

Response::success([
    'campaign' => [
        'id' => (int) $campaign['id'],
        'name' => $campaign['name'],
        'status' => $campaign['status'],
        'total_recipients' => (int) ($campaign['total_recipients'] ?? 0),
        'total_sent' => (int) ($campaign['total_sent'] ?? 0),
        'total_failed' => (int) ($campaign['total_failed'] ?? 0),
        'log_file_path' => $campaign['log_file_path'],
    ],
    'logFile' => [
        'exists' => $logPath !== null,
        'sizeBytes' => $logPath !== null ? filesize($logPath) : 0,
        'relativePath' => $campaign['log_file_path'],
    ],
    'batches' => [
        'total' => (int) ($batchStats['total'] ?? 0),
        'pending' => (int) ($batchStats['pending'] ?? 0),
        'processing' => (int) ($batchStats['processing'] ?? 0),
        'done' => (int) ($batchStats['done'] ?? 0),
        'failed' => (int) ($batchStats['failed'] ?? 0),
        'retrying' => (int) ($batchStats['retrying'] ?? 0),
    ],
    'workers' => [
        'total' => (int) ($workerStats['total'] ?? 0),
        'running' => (int) ($workerStats['running'] ?? 0),
        'failed' => (int) ($workerStats['failed'] ?? 0),
        'stale' => (int) ($workerStats['stale'] ?? 0),
    ],
    'lastError' => $lastError === false ? null : (string) $lastError,
]);
