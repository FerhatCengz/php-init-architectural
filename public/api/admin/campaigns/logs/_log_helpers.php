<?php
/**
 * Kampanya log endpoint yardımcıları.
 * JSONL dosyaları sadece campaign.log_file_path üzerinden okunur.
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';

function campaignLogsRequireGet(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        Response::error('Method Not Allowed', 405);
    }
}

function campaignLogsCampaignId(): int
{
    $campaignId = (int) ($_GET['campaign_id'] ?? 0);
    if ($campaignId <= 0) {
        Response::error('"campaign_id" query parametresi zorunludur.', 422);
    }
    return $campaignId;
}

function campaignLogsFetchCampaign(PDO $db, int $campaignId): array
{
    $stmt = $db->prepare('
        SELECT id, name, status, total_recipients, total_sent, total_failed, log_file_path
        FROM campaigns
        WHERE id = :id
        LIMIT 1
    ');
    $stmt->bindValue(':id', $campaignId, PDO::PARAM_INT);
    $stmt->execute();
    $campaign = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$campaign) {
        Response::error("Kampanya #{$campaignId} bulunamadı.", 404);
    }

    return $campaign;
}

function campaignLogsLimit(int $default = 100, int $max = 250): int
{
    return max(1, min($max, (int) ($_GET['limit'] ?? $default)));
}

function campaignLogsOffset(): int
{
    return max(0, (int) ($_GET['offset'] ?? 0));
}

function campaignLogsSafePath(?string $relativePath): ?string
{
    $relativePath = trim((string) $relativePath);
    if ($relativePath === '') {
        return null;
    }

    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if (!str_starts_with($relativePath, 'storage/logs/campaigns/')) {
        return null;
    }

    $fullPath = PUBLIC_ROOT . '/' . $relativePath;
    $storageRoot = realpath(STORAGE_ROOT);
    $realPath = is_file($fullPath) ? realpath($fullPath) : false;

    if ($storageRoot === false || $realPath === false || !str_starts_with($realPath, $storageRoot . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $realPath;
}

function campaignLogsNormalizeEvent(array $row, int $lineNumber): array
{
    $message = (string) ($row['msg'] ?? $row['error'] ?? $row['action'] ?? '');

    return [
        'line'      => $lineNumber,
        'ts'        => $row['ts'] ?? null,
        'level'     => $row['level'] ?? null,
        'action'    => $row['action'] ?? null,
        'recipient' => $row['recipient'] ?? null,
        'batchId'   => isset($row['batch_id']) ? (int) $row['batch_id'] : null,
        'workerId'  => $row['worker_id'] ?? null,
        'retry'     => isset($row['retry']) ? (int) $row['retry'] : null,
        'message'   => $message,
        'raw'       => $row,
    ];
}

function campaignLogsEventMatches(array $event, string $level, string $query, ?int $batchId): bool
{
    if ($level !== '' && strtoupper((string) ($event['level'] ?? '')) !== $level) {
        return false;
    }

    if ($batchId !== null && (int) ($event['batchId'] ?? 0) !== $batchId) {
        return false;
    }

    if ($query !== '') {
        $haystack = strtolower(json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        if (!str_contains($haystack, strtolower($query))) {
            return false;
        }
    }

    return true;
}
