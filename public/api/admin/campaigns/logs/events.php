<?php
/**
 * GET /api/admin/campaigns/logs/events?campaign_id=123&cursor=0&limit=100&level=ERROR&q=a@b.com&batch_id=42
 */

require_once __DIR__ . '/_log_helpers.php';

campaignLogsRequireGet();
// Kampanya olay kayıtlarını görüntülemek salt-okuma işlemidir.
AuthMiddleware::requireAdminPermission('campaigns.read');

$campaignId = campaignLogsCampaignId();
$limit = campaignLogsLimit(100, 250);
$cursor = max(0, (int) ($_GET['cursor'] ?? 0));
$level = strtoupper(trim((string) ($_GET['level'] ?? '')));
$query = trim((string) ($_GET['q'] ?? ''));
$batchIdParam = trim((string) ($_GET['batch_id'] ?? ''));
$batchId = $batchIdParam !== '' && ctype_digit($batchIdParam) ? (int) $batchIdParam : null;

if ($level !== '' && !in_array($level, ['INFO', 'WARN', 'ERROR'], true)) {
    $level = '';
}

$db = DbConnection::getInstance()->getConnection();
$campaign = campaignLogsFetchCampaign($db, $campaignId);
$logPath = campaignLogsSafePath($campaign['log_file_path'] ?? null);

if ($logPath === null) {
    Response::success([
        'items' => [],
        'nextCursor' => null,
        'hasMore' => false,
        'scanned' => 0,
        'logFile' => ['exists' => false, 'sizeBytes' => 0],
    ]);
}

$fp = fopen($logPath, 'r');
if ($fp === false) {
    Response::error('Log dosyası okunamadı.', 500);
}

$items = [];
$lineNumber = 0;
$scanned = 0;
$maxScan = 50000;

while (($line = fgets($fp)) !== false) {
    $lineNumber++;

    if ($lineNumber <= $cursor) {
        continue;
    }

    $scanned++;
    if ($scanned > $maxScan) {
        break;
    }

    $decoded = json_decode($line, true);
    if (!is_array($decoded)) {
        continue;
    }

    $event = campaignLogsNormalizeEvent($decoded, $lineNumber);
    if (!campaignLogsEventMatches($event, $level, $query, $batchId)) {
        continue;
    }

    $items[] = $event;
    if (count($items) >= $limit) {
        break;
    }
}

$hasMore = !feof($fp);
fclose($fp);

Response::success([
    'items' => $items,
    'nextCursor' => $hasMore ? $lineNumber : null,
    'hasMore' => $hasMore,
    'scanned' => $scanned,
    'logFile' => [
        'exists' => true,
        'sizeBytes' => filesize($logPath),
    ],
]);
