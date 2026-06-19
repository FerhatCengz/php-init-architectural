<?php
/**
 * GET /api/admin/campaigns/logs/batches?campaign_id=123&status=failed&limit=100&offset=0
 */

require_once __DIR__ . '/_log_helpers.php';

campaignLogsRequireGet();
// Batch kayıtlarını görüntülemek kampanya okuma yetkisinin kapsamındadır.
AuthMiddleware::requireAdminPermission('campaigns.read');

$campaignId = campaignLogsCampaignId();
$limit = campaignLogsLimit(100, 250);
$offset = campaignLogsOffset();
$status = trim((string) ($_GET['status'] ?? ''));
$errorOnly = filter_var($_GET['error'] ?? false, FILTER_VALIDATE_BOOLEAN);
$allowedStatuses = ['pending', 'processing', 'done', 'failed'];

$db = DbConnection::getInstance()->getConnection();
campaignLogsFetchCampaign($db, $campaignId);

$where = ['campaign_id = :campaign_id'];
$bindings = [':campaign_id' => $campaignId];

if ($errorOnly) {
    $where[] = "(status = 'failed' OR fail_count > 0 OR (error_msg IS NOT NULL AND error_msg <> ''))";
} elseif ($status !== '' && in_array($status, $allowedStatuses, true)) {
    $where[] = 'status = :status';
    $bindings[':status'] = $status;
}

$whereSql = implode(' AND ', $where);

$countStmt = $db->prepare("SELECT COUNT(*) FROM campaign_batches WHERE {$whereSql}");
foreach ($bindings as $key => $value) {
    $countStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$countStmt->execute();
$total = (int) $countStmt->fetchColumn();

$stmt = $db->prepare("
    SELECT id, offset_val, batch_size, status, locked_by, locked_at, run_after,
           sent_count, fail_count, retry_count, max_retries, error_msg,
           started_at, finished_at
    FROM campaign_batches
    WHERE {$whereSql}
    ORDER BY id DESC
    LIMIT :limit OFFSET :offset
");
foreach ($bindings as $key => $value) {
    $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$items = array_map(static fn(array $row): array => [
    'id' => (int) $row['id'],
    'offsetVal' => (int) $row['offset_val'],
    'batchSize' => (int) $row['batch_size'],
    'status' => $row['status'],
    'lockedBy' => $row['locked_by'],
    'lockedAt' => $row['locked_at'],
    'runAfter' => $row['run_after'],
    'sentCount' => (int) $row['sent_count'],
    'failCount' => (int) $row['fail_count'],
    'retryCount' => (int) $row['retry_count'],
    'maxRetries' => (int) $row['max_retries'],
    'errorMsg' => $row['error_msg'],
    'startedAt' => $row['started_at'],
    'finishedAt' => $row['finished_at'],
], $stmt->fetchAll(PDO::FETCH_ASSOC));

Response::success([
    'items' => $items,
    'pagination' => [
        'totalItems' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'hasMore' => ($offset + $limit) < $total,
    ],
]);
