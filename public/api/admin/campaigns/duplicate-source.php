<?php
/**
 * [API: KAMPANYA ÇOĞALTMA KAYNAĞI]
 * GET /api/admin/campaigns/duplicate-source?campaign_id=123
 *
 * Mevcut bir kampanyadan YENİ bir kampanya oluşturmak için gereken
 * reconstruction verisini döndürür. Wizard bu cevabı alıp dolu açılır.
 *
 * Tasarım Notu:
 *   - status.php polling endpoint'i olduğundan büyük `segment_ref` JSON'unu
 *     oraya koymuyoruz; çoğaltma için ayrı, tek-seferlik bu endpoint kullanılır.
 *   - Schedule/spread, metrikler ve log DÖNDÜRÜLMEZ — yeni gönderim sıfırdan kurulur.
 *   - segment_type === 'file' ise dosya (source.csv) rehydrate edilmez;
 *     `requiresReupload: true` bayrağıyla kullanıcı dosyayı tekrar yükler.
 *
 * Response (200):
 * {
 *   "status": "success",
 *   "data": {
 *     "channel": "email",
 *     "name": "Burs Duyurusu",
 *     "subject": "...",
 *     "body": "...",
 *     "segment_type": "all_filtered",
 *     "segment_ref": { ... },
 *     "requiresReupload": false,
 *     "provider": "AMAZON SES",
 *     "sender": {
 *       "accountId": 4,
 *       "providerKey": "AWSSes",
 *       "headerId": null,
 *       "fromEmail": "noreply@YOUTHLEARN.co",
 *       "fromName": "YOUTHLEARN",
 *       "accountExists": true
 *     }
 *   }
 * }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

/**
 * Kampanya gövdesini güvenli şekilde çözer: önce inline, yoksa storage dosyası.
 * status.php'deki çözümlemenin sadeleştirilmiş, bağımsız kopyasıdır.
 */
function duplicateSourceResolveBody(int $campaignId, ?string $inlineBody, ?string $bodyPath): ?string
{
    $inline = trim((string) $inlineBody);
    if ($inline !== '') {
        return (string) $inlineBody;
    }

    $relativePath = ltrim(str_replace('\\', '/', trim((string) $bodyPath)), '/');
    if ($relativePath === '' || !str_starts_with($relativePath, 'storage/campaigns/' . $campaignId . '/')) {
        return null;
    }

    $fullPath = PUBLIC_ROOT . '/' . $relativePath;
    $campaignStorageRoot = realpath(STORAGE_ROOT . '/campaigns/' . $campaignId);
    $realPath = is_file($fullPath) ? realpath($fullPath) : false;

    if (
        $campaignStorageRoot === false
        || $realPath === false
        || !str_starts_with($realPath, $campaignStorageRoot . DIRECTORY_SEPARATOR)
    ) {
        return null;
    }

    $body = file_get_contents($realPath);
    return (is_string($body) && trim($body) !== '') ? $body : null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

/*
 * Bu endpoint mevcut kampanyayı yeni bir kampanya oluşturma sihirbazına
 * dönüştürür. Yalnızca mesaj gönderme izni yeterli değildir; çoğaltma işlemi
 * yeni kayıt oluşturacağı için campaigns.create izni zorunludur.
 */
AuthMiddleware::requireAdminPermission('campaigns.create');

// ─── Girdi Doğrulama ──────────────────────────────────────────────────────────

$campaignId = (int) ($_GET['campaign_id'] ?? 0);
if ($campaignId <= 0) {
    Response::error('"campaign_id" query parametresi zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();

$stmt = $db->prepare('
    SELECT c.id, c.name, c.channel, c.subject, c.body, c.body_path,
           c.segment_type, c.segment_ref,
           c.provider, c.sender_account_id, c.sender_header_id,
           c.from_email, c.from_name,
           sa.id          AS sender_account_exists,
           sa.provider_key AS sender_provider_key,
           sa.channel      AS sender_account_channel
    FROM   campaigns c
    LEFT JOIN sender_accounts sa ON sa.id = c.sender_account_id
    WHERE  c.id = :id
    LIMIT  1
');
$stmt->bindValue(':id', $campaignId, PDO::PARAM_INT);
$stmt->execute();
$campaign = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$campaign) {
    Response::error("Kampanya #{$campaignId} bulunamadı.", 404);
}

// ─── segment_ref decode ────────────────────────────────────────────────────────

$segmentType = trim((string) ($campaign['segment_type'] ?? ''));
$segmentRefRaw = (string) ($campaign['segment_ref'] ?? '');
$segmentRef = $segmentRefRaw !== '' ? json_decode($segmentRefRaw, true) : null;
if (!is_array($segmentRef)) {
    $segmentRef = null;
}

// Dosya kaynağı rehydrate edilemez (Faz 1) — kullanıcı dosyayı tekrar yükler.
$requiresReupload = ($segmentType === 'file');

// ─── Gönderici hesap doğrulaması ───────────────────────────────────────────────

$accountExists = $campaign['sender_account_exists'] !== null;

// ─── Cevap ────────────────────────────────────────────────────────────────────

Response::success([
    'channel'          => $campaign['channel'],
    'name'             => $campaign['name'],
    'subject'          => $campaign['subject'],
    'body'             => duplicateSourceResolveBody(
        $campaignId,
        $campaign['body'] ?? null,
        $campaign['body_path'] ?? null,
    ),
    'segment_type'     => $segmentType !== '' ? $segmentType : null,
    'segment_ref'      => $segmentRef,
    'requiresReupload' => $requiresReupload,
    'provider'         => $campaign['provider'],
    'sender' => [
        'accountId'     => $accountExists ? (int) $campaign['sender_account_id'] : null,
        'providerKey'   => $accountExists ? ($campaign['sender_provider_key'] ?? $campaign['provider']) : null,
        'channel'       => $accountExists ? ($campaign['sender_account_channel'] ?? $campaign['channel']) : null,
        'headerId'      => ($accountExists && $campaign['sender_header_id'] !== null)
            ? (int) $campaign['sender_header_id']
            : null,
        'fromEmail'     => $accountExists ? $campaign['from_email'] : null,
        'fromName'      => $campaign['from_name'],
        'accountExists' => $accountExists,
    ],
]);
