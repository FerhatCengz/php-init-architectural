<?php
/**
 * Kampanya Oluşturma (v2 — Worker Mimarisi)
 *
 * Kampanyayı DB'ye INSERT eder ve isteğe bağlı olarak kuyruğa alır veya zamanlar.
 * Senkron gönderim YAPILMAZ — tüm gönderim background worker tarafından yürütülür.
 *
 * Mimar Notu (v1 → v2 farkları):
 *   v1: create.php hem INSERT hem senkron gönderim yapıyordu. 50.000 alıcılı kampanyada
 *       request 10+ dakika sürebiliyordu → timeout riski, UX kaybı.
 *   v2: create.php sadece INSERT + status geçişi yapar (ms seviyesi).
 *       Gönderim CampaignScheduler → BatchWorker → BatchProcessor zincirinde arka planda yapılır.
 *
 * POST /api/admin/campaigns/create
 * {
 *   name              : string,
 *   channel           : 'sms' | 'email',
 *   sender_account_id : number,
 *   sender_header_id  : number?,
 *   provider          : string,
 *   segment_type      : 'all_filtered' | 'manual' | 'query_dsl',
 *   segment_ref       : { source, filters?, excluded_ids?, candidate_ids?, query_dsl? },
 *   content           : { body, subject?, fallback_variables?, sms_settings? },
 *   from_local_part?  : string,
 *   from_domain?      : string,
 *   from_name?        : string,
 *   scheduled_date?   : string | null,
 *   spread_config?    : { start, end } | null,
 *   auto_send?        : bool (default: true) — false ise sadece draft oluşturur
 * }
 *
 * Response (202):
 * {
 *   "status": "success",
 *   "message": "Kampanya oluşturuldu ve kuyruğa alındı.",
 *   "data": {
 *     "campaign_id": 123,
 *     "campaign_status": "queued",
 *     "total_recipients": 5000,
 *     "log_file_path": "storage/logs/campaigns/xxx.jsonl"
 *   }
 * }
 */

// Kaynak limitleri: gönderim artık worker'da yapılıyor.
// Segment çözümleme için makul limit.
set_time_limit(120);
ini_set('memory_limit', '256M');

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_audience_engine.php';
require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';
require_once __DIR__ . '/../../../services/MasterDataCampaignHelper.php';
require_once __DIR__ . '/../../../services/Providers/SenderAccountRepository.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignConstants.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignQueueService.php';
// Mimar Notu: Cron modülleri PROJECT_ROOT/PUBLIC_ROOT/STORAGE_ROOT sabitine bağımlı.
//             API bağlamında bootstrap.php yüklenmediği için burada tanımlanır.
//             common.php PUBLIC_ROOT ve STORAGE_ROOT'u zaten tanımlar.
// Otomatik yapı tespiti — nested (public/cron-jobs) ve flat (cron-jobs/) deploy
// için tek koddan çalışır. dirname(__DIR__, 4) sabit derinliği FLAT deploy'da
// yanlış yola çıkar; bunun yerine PUBLIC_ROOT'tan türetiyoruz.
if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', basename(PUBLIC_ROOT) === 'public' ? dirname(PUBLIC_ROOT) : PUBLIC_ROOT);
}
// Inline scheduler bağımlılıkları — kampanya oluşturulduğunda hemen tetiklenir
require_once __DIR__ . '/../../../cron-jobs/Campaign/JsonlLogger.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/SegmentQueryValidator.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchClaimer.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/SpreadPlanner.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchBuilder.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchProcessor.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchWorker.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/StaleWorkerRecovery.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/WorkerSpawner.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignScheduler.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

function campaignExtractTemplateVariables(string ...$templates): array
{
    $keys = [];
    foreach ($templates as $template) {
        if ($template === '' || strpos($template, '{{') === false) {
            continue;
        }
        if (!preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}/u', $template, $matches)) {
            continue;
        }
        foreach ($matches[1] ?? [] as $rawKey) {
            $key = trim((string) $rawKey);
            if ($key !== '') {
                $keys[$key] = true;
            }
        }
    }
    return array_keys($keys);
}

function campaignCleanCsvHeader(array $header): array
{
    $clean = array_map(static fn($value): string => trim((string) $value), $header);
    if (isset($clean[0])) {
        $clean[0] = preg_replace('/^\xEF\xBB\xBF/', '', $clean[0]) ?? $clean[0];
    }
    return $clean;
}

function campaignFileVariableMatchesColumn(string $variableKey, array $columns): bool
{
    $trimmedKey = trim($variableKey);
    foreach ($columns as $column) {
        if (trim((string) $column) === $trimmedKey) {
            return true;
        }
    }
    return false;
}

function campaignFileRowIsProcessable(array $header, array $row, string $contactColumn): bool
{
    if (count($row) !== count($header)) {
        return false;
    }

    $recipient = array_combine($header, $row);
    if (!is_array($recipient)) {
        return false;
    }

    return trim((string) ($recipient[$contactColumn] ?? '')) !== '';
}

function campaignCountProcessableFileRows(string $filePath, string $contactColumn): int
{
    $fp = fopen($filePath, 'r');
    if ($fp === false) {
        return 0;
    }

    $header = fgetcsv($fp);
    if (!is_array($header) || empty($header)) {
        fclose($fp);
        return 0;
    }

    $header = campaignCleanCsvHeader($header);
    $count  = 0;
    while (($row = fgetcsv($fp)) !== false) {
        if (campaignFileRowIsProcessable($header, $row, $contactColumn)) {
            $count++;
        }
    }

    fclose($fp);
    return $count;
}

function campaignDeleteDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            campaignDeleteDirectory($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function campaignPersistUploadedFile(string $tmpPath, string $destPath, string $label): void
{
    $destDir = dirname($destPath);
    if (!is_dir($destDir) && !mkdir($destDir, 0775, true)) {
        throw new RuntimeException("{$label} hedef dizini oluşturulamadı.");
    }

    @chmod($destDir, 0775);

    if (!is_writable($destDir)) {
        Logger::error("[KAMPANYA_OLUŞTUR] {$label} hedef dizini yazılabilir değil: {$destDir}");
        throw new RuntimeException("{$label} hedef dizinine yazılamıyor.");
    }

    if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
        Logger::error("[KAMPANYA_OLUŞTUR] {$label} geçici dosyası okunamıyor: {$tmpPath}");
        throw new RuntimeException("{$label} geçici dosyası okunamadı.");
    }

    if (move_uploaded_file($tmpPath, $destPath)) {
        return;
    }

    $lastError = error_get_last();
    Logger::warn('[KAMPANYA_OLUŞTUR] move_uploaded_file başarısız; güvenli kopyalama deneniyor.', [
        'label'          => $label,
        'tmp_path'       => $tmpPath,
        'dest_path'      => $destPath,
        'tmp_size'       => filesize($tmpPath) ?: 0,
        'is_uploaded'    => is_uploaded_file($tmpPath),
        'dest_writable'  => is_writable($destDir),
        'last_error'     => $lastError['message'] ?? null,
    ]);

    if (is_uploaded_file($tmpPath) && @copy($tmpPath, $destPath)) {
        @unlink($tmpPath);
        return;
    }

    Logger::error("[KAMPANYA_OLUŞTUR] {$label} kalıcı dosyaya taşınamadı: {$destPath}");
    throw new RuntimeException("{$label} sunucuya kaydedilemedi.");
}

/*
 * Kampanya oluşturma yetkisi, kanal üzerinden mesaj gönderebilme yetkisinden
 * ayrıdır. Kullanıcının SMS veya e-posta gönderebilmesi tek başına yeni bir
 * kampanya oluşturmasına izin vermemelidir.
 */
$admin = AuthMiddleware::requireAdminPermission('campaigns.create');

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$isMultipart = str_contains($contentType, 'multipart/form-data');
$input = $isMultipart
    ? campaignReadMultipartPayload('payload', 'Kampanya')
    : getJsonInput();

if (!is_array($input)) {
    Response::error('Geçersiz kampanya payload formatı.', 422);
}

// ─── Doğrulama ────────────────────────────────────────────────────────────────

$name             = trim((string) ($input['name']          ?? ''));
$channel          = trim((string) ($input['channel']       ?? ''));
$provider         = trim((string) ($input['provider']      ?? ''));
$senderAccountId  = (int)   ($input['sender_account_id']  ?? 0);
$senderHeaderId   = isset($input['sender_header_id']) && $input['sender_header_id'] !== null
    ? (int) $input['sender_header_id']
    : null;
$fromLocalPart    = trim((string) ($input['from_local_part'] ?? ''));
$fromDomain       = strtolower(trim((string) ($input['from_domain'] ?? '')));
$fromNameInput    = trim((string) ($input['from_name'] ?? ''));
$segmentType      = trim((string) ($input['segment_type']  ?? ''));
$segmentRef       = (array) ($input['segment_ref']         ?? []);
$content          = (array) ($input['content']             ?? []);
$scheduledDate    = $input['scheduled_date'] ?? null;
$spreadConfigRaw  = $input['spread_config'] ?? null;
$autoSend         = (bool) ($input['auto_send'] ?? true);

if ($name === '') {
    Response::error('"name" alanı zorunludur.', 422);
}
if (!in_array($channel, ['sms', 'email'], true)) {
    Response::error('"channel" sms veya email olmalıdır.', 422);
}

/*
 * campaigns.create ana oluşturma yetkisidir. Kanal izni ise seçilen iletişim
 * kanalının kullanılmasına ayrıca izin verir. Kanal payload'dan okunduktan
 * sonra doğru ve dar izin burada zorunlu tutulur.
 */
$requiredChannelPermission = $channel === 'sms'
    ? 'notifications.smsSend'
    : 'notifications.mailSend';
AuthMiddleware::requireAdminPermission($requiredChannelPermission);

if (!in_array($segmentType, ['all_filtered', 'manual', 'query_dsl', 'file'], true)) {
    Response::error('"segment_type" all_filtered, manual, query_dsl veya file olmalıdır.', 422);
}
if ($senderAccountId <= 0) {
    Response::error('"sender_account_id" zorunludur (gönderici hesabı seçilmedi).', 422);
}

$bodyTemplate = (string) ($content['body'] ?? '');
if (trim($bodyTemplate) === '') {
    Response::error('Mesaj içeriği boş olamaz.', 422);
}

$source   = trim((string) ($segmentRef['source'] ?? 'platform'));
if (!in_array($source, ['platform', 'external', 'masterdata'], true)) {
    $source = 'platform';
}

$fallbacks   = (array) ($content['fallback_variables'] ?? []);
$smsSettings = (array) ($content['sms_settings']       ?? []);

// ─── Aday Listesi → Segment Çözümleme ────────────────────────────────────────
// Mimar Notu: Segment'i DB-native format'a çeviriyoruz.
// Worker batch işlerken bu segment_ref'ten alıcıları çekecek.

$db = DbConnection::getInstance()->getConnection();

$dbSegmentType  = 'manual';
$dbSegmentRef   = '';
$recipientCount = 0;

// Toplu hariç tutma listeleri (all_filtered ve query_dsl her ikisinde de geçerli)
$globalExcludeEmails = array_values(array_filter(array_map(
    static fn($e) => strtolower(trim((string) $e)),
    array_merge(
        (array) ($segmentRef['exclude_emails'] ?? []),
        (array) ($segmentRef['query_dsl']['globalExclude']['emails'] ?? [])
    )
)));
$globalExcludePhones = array_values(array_filter(array_map(
    static fn($p) => trim((string) $p),
    array_merge(
        (array) ($segmentRef['exclude_phones'] ?? []),
        (array) ($segmentRef['query_dsl']['globalExclude']['phones'] ?? [])
    )
)));

if ($segmentType === 'all_filtered') {
    $filters     = (array) ($segmentRef['filters']      ?? []);
    $excludedIds = array_values(array_filter((array) ($segmentRef['excluded_ids'] ?? [])));

    // globalExclude'u filters'a taşı — MasterDataCampaignHelper bunu API'ye iletir
    if (!empty($globalExcludeEmails)) $filters['excludeEmails'] = $globalExcludeEmails;
    if (!empty($globalExcludePhones)) $filters['excludePhones'] = $globalExcludePhones;

    if ($source === 'masterdata') {
        // MasterData adayları harici API'de — filtre kriterleri saklanır,
        // alıcı çözümleme BatchProcessor tarafından sayfalı API çağrısıyla yapılır.
        try {
            $mdResult = callMasterDataFilterApi($filters, 1, 1);
        } catch (RuntimeException $e) {
            error_log('[CREATE] MasterData sayım hatası: ' . $e->getMessage());
            Response::error('MasterData bağlantısı kurulamadı, kampanya oluşturulamadı.', 502);
        }

        $recipientCount = $mdResult['total'];
        if ($recipientCount === 0) {
            Response::error('Hedef kitlede gönderilecek aday bulunamadı.', 422);
        }

        $dbSegmentType = 'masterdata_filtered';
        $dbSegmentRef  = json_encode(
            ['filters' => $filters, 'excluded_ids' => $excludedIds],
            JSON_UNESCAPED_UNICODE
        );
    } else {
        // platform / external — local DB'den adayları çözümle
        $candidates = fetchAllFilteredCandidates($db, $source, $filters, $excludedIds, 50000, $globalExcludeEmails, $globalExcludePhones);

        if (empty($candidates)) {
            Response::error('Hedef kitlede gönderilecek aday bulunamadı.', 422);
        }

        $recipientCount = count($candidates);
        $dbSegmentRef   = json_encode($candidates, JSON_UNESCAPED_UNICODE);
        // $dbSegmentType 'manual' kalır — çözümlenmiş liste olarak saklanır
    }

} elseif ($segmentType === 'query_dsl') {
    $dsl        = (array) ($segmentRef['query_dsl'] ?? []);
    $dslSources = (array) ($dsl['sources'] ?? ['platform']);
    $rawGroups  = (array) ($dsl['conditionGroups'] ?? []);
    $globalExclude = ['emails' => $globalExcludeEmails, 'phones' => $globalExcludePhones];
    $result     = aqRunQueryDsl($db, $dslSources, $rawGroups, 50000, 15, $globalExclude);
    $candidates = $result['candidates'];

    if (empty($candidates)) {
        Response::error('Hedef kitlede gönderilecek aday bulunamadı.', 422);
    }

    $recipientCount = count($candidates);
    $dbSegmentRef   = json_encode($candidates, JSON_UNESCAPED_UNICODE);

} elseif ($segmentType === 'file') {
    // ─── Dosya segment: yükleme doğrulama ─────────────────────────────────────
    // Mimar Notu: Gerçek dosya kaydetme INSERT sonrasında yapılır (kampanya ID gerekli).
    //             Burada yalnızca upload varlığı ve contact_column doğrulanır.
    //             segment_ref placeholder olarak yazılır, ID sonrasında güncellenir.

    if (!$isMultipart || empty($_FILES['source_file']) || $_FILES['source_file']['error'] !== UPLOAD_ERR_OK) {
        $uploadError = $_FILES['source_file']['error'] ?? -1;
        Response::error("Dosya kaynağı için source_file yüklenmelidir (hata kodu: {$uploadError}).", 422);
    }

    $contactColumn = trim((string) ($segmentRef['contact_column'] ?? ''));
    if ($contactColumn === '') {
        Response::error('Dosya kaynağı için contact_column zorunludur.', 422);
    }

    $sourceFp = fopen((string) $_FILES['source_file']['tmp_name'], 'r');
    if ($sourceFp === false) {
        Response::error('Kaynak dosya okunamadı.', 422);
    }
    $sourceColumns = fgetcsv($sourceFp);
    fclose($sourceFp);

    if (!is_array($sourceColumns) || empty($sourceColumns)) {
        Response::error('Kaynak dosyada header satırı bulunamadı.', 422);
    }
    $sourceColumns = campaignCleanCsvHeader($sourceColumns);

    if (!campaignFileVariableMatchesColumn($contactColumn, $sourceColumns)) {
        Response::error("İletişim kolonu dosyada bulunamadı: {$contactColumn}", 422);
    }

    $templateVariables = campaignExtractTemplateVariables(
        (string) ($content['subject'] ?? ''),
        $bodyTemplate
    );
    $invalidVariables = array_values(array_filter(
        $templateVariables,
        static fn(string $key): bool => !campaignFileVariableMatchesColumn($key, $sourceColumns)
    ));

    if (!empty($invalidVariables)) {
        Response::error(
            'Dosyada olmayan değişken kullanıldı: ' . implode(', ', array_map(static fn(string $key): string => '{{' . $key . '}}', $invalidVariables)),
            422
        );
    }

    $recipientCount = campaignCountProcessableFileRows((string) $_FILES['source_file']['tmp_name'], $contactColumn);
    if ($recipientCount === 0) {
        Response::error('Dosya kaynağında işlenebilir alıcı satırı bulunamadı.', 422);
    }
    $dbSegmentType  = 'file';
    // Yol INSERT sonrasında belirleneceğinden boş bırakılır
    $dbSegmentRef   = json_encode(['path' => '', 'contact_column' => $contactColumn], JSON_UNESCAPED_UNICODE);

} else {
    // manual
    $candidateIds = array_values(array_filter((array) ($segmentRef['candidate_ids'] ?? [])));
    if (empty($candidateIds)) {
        Response::error('Manuel seçimde en az bir aday gereklidir.', 422);
    }

    if ($source === 'masterdata') {
        $candidatesData = (array) ($segmentRef['candidates_data'] ?? []);
        $candidates = fetchMasterDataCandidates($candidatesData, $candidateIds);
    } else {
        $candidates = fetchManualCandidates($db, $source, $candidateIds);
    }

    if (empty($candidates)) {
        Response::error('Seçilen adaylar bulunamadı.', 422);
    }

    $recipientCount = count($candidates);
    $dbSegmentRef   = json_encode($candidates, JSON_UNESCAPED_UNICODE);
}

// ─── Gönderici hesabı doğrulama ───────────────────────────────────────────────

$senderRepo = new SenderAccountRepository();
try {
    $senderAccount = $senderRepo->findById($senderAccountId);
} catch (RuntimeException $e) {
    Response::error('Seçilen gönderici hesabı bulunamadı.', 404);
}
if ($senderAccount->channel !== $channel) {
    Response::error("Seçilen hesap '{$channel}' kanalı için kullanılamaz (hesap kanalı: {$senderAccount->channel}).", 422);
}
if (!$senderAccount->isActive) {
    Response::error('Seçilen gönderici hesabı pasif durumda.', 422);
}

// E-posta from adresi doğrulama
if ($channel === 'email') {
    $rawDomains = $senderAccount->config['Domains'] ?? [];
    if (is_string($rawDomains) && $rawDomains !== '') {
        $rawDomains = [$rawDomains];
    }
    $verifiedDomains = array_values(array_filter(array_map(
        static fn($d) => strtolower(trim((string) $d)),
        (array) $rawDomains
    )));

    if (empty($verifiedDomains)) {
        Response::error('Bu hesabın doğrulanmış (verified) domain tanımı yok.', 422);
    }

    if ($fromLocalPart === '' || !preg_match('/^[A-Za-z0-9._+-]+$/', $fromLocalPart)) {
        Response::error('"from_local_part" geçerli bir e-posta öncesi olmalıdır.', 422);
    }

    if ($fromDomain === '') {
        if (count($verifiedDomains) === 1) {
            $fromDomain = $verifiedDomains[0];
        } else {
            Response::error('Bu hesapta birden fazla domain var; lütfen "from_domain" seçin.', 422);
        }
    }
    if (!in_array($fromDomain, $verifiedDomains, true)) {
        Response::error('Seçilen "from_domain" hesabın verified domain listesinde değil.', 422);
    }
}

// SMS başlığı doğrulama
if ($channel === 'sms') {
    if ($senderHeaderId !== null) {
        try {
            $headerObj = $senderRepo->findHeaderById($senderHeaderId);
        } catch (RuntimeException $e) {
            Response::error('Seçilen SMS başlığı bulunamadı.', 404);
        }
        if ($headerObj->senderAccountId !== $senderAccount->id) {
            Response::error('Seçilen başlık bu hesaba ait değil.', 422);
        }
        if (!$headerObj->isActive) {
            Response::error('Seçilen SMS başlığı pasif durumda.', 422);
        }
    } else {
        $defaultHeader = $senderRepo->findDefaultHeaderForAccount($senderAccount->id);
        if ($defaultHeader === null || $defaultHeader->header === '') {
            Response::error('SMS hesabının onaylı başlığı yok; lütfen bir başlık seçin.', 422);
        }
        $senderHeaderId = $defaultHeader->id;
    }
}

// ─── Email subject ────────────────────────────────────────────────────────────

$subject = null;
if ($channel === 'email') {
    $subject = trim((string) ($content['subject'] ?? $name));
    if ($subject === '') {
        Response::error('Email kampanyalarında konu satırı (subject) zorunludur.', 422);
    }
}

// ─── SMS mesajını hazırla (opt-out eki dahil) ─────────────────────────────────

$finalBody = $bodyTemplate;
if ($channel === 'sms') {
    $finalBody = buildFinalSmsMessage($bodyTemplate, $smsSettings);
}

// ─── DB INSERT + Zorunlu Kaynak Dosyası ────────────────────────────────────────

$adminId = $admin['id'] ?? $admin['context']['id'] ?? '';
$campaignId = 0;
$campaignStorageDir = null;

try {
    $db->beginTransaction();

    // E-posta kanalında gönderici adresini birleştir (local@domain)
    $fromEmail = ($channel === 'email' && $fromLocalPart !== '' && $fromDomain !== '')
        ? ($fromLocalPart . '@' . $fromDomain)
        : null;
    $fromNameSave = ($fromNameInput !== '') ? $fromNameInput : null;

    $stmt = $db->prepare('
        INSERT INTO campaigns (
            channel, status, name, subject, body,
            segment_type, segment_ref,
            provider, sender_account_id, sender_header_id,
            from_email, from_name,
            total_recipients,
            created_by, created_at, updated_at
        ) VALUES (
            :channel, :status, :name, :subject, :body,
            :segment_type, :segment_ref,
            :provider, :sender_account_id, :sender_header_id,
            :from_email, :from_name,
            :total_recipients,
            :created_by, NOW(), NOW()
        )
    ');

    $stmt->bindValue(':channel',           $channel,                          PDO::PARAM_STR);
    $stmt->bindValue(':status',            CampaignConstants::STATUS_DRAFT,   PDO::PARAM_STR);
    $stmt->bindValue(':name',              $name,                             PDO::PARAM_STR);
    $stmt->bindValue(':subject',           $subject,                          PDO::PARAM_STR);
    $stmt->bindValue(':body',              $finalBody,                        PDO::PARAM_STR);
    $stmt->bindValue(':segment_type',      $dbSegmentType,                    PDO::PARAM_STR);
    $stmt->bindValue(':segment_ref',       $dbSegmentRef,                     PDO::PARAM_STR);
    $stmt->bindValue(':provider',          $provider,                         PDO::PARAM_STR);
    $stmt->bindValue(':sender_account_id', $senderAccountId,                  PDO::PARAM_INT);
    $stmt->bindValue(':sender_header_id',  $senderHeaderId,                   PDO::PARAM_INT);
    $stmt->bindValue(':from_email',        $fromEmail,                        PDO::PARAM_STR);
    $stmt->bindValue(':from_name',         $fromNameSave,                     PDO::PARAM_STR);
    $stmt->bindValue(':total_recipients',  $recipientCount,                   PDO::PARAM_INT);
    $stmt->bindValue(':created_by',        $adminId,                          PDO::PARAM_STR);
    $stmt->execute();

    $campaignId = (int) $db->lastInsertId();

    if ($segmentType === 'file') {
        $campaignStorageDir = STORAGE_ROOT . '/campaigns/' . $campaignId;

        $sourceCsvPath = $campaignStorageDir . '/source.csv';
        campaignPersistUploadedFile((string) $_FILES['source_file']['tmp_name'], $sourceCsvPath, 'Kaynak dosyası');

        $relPath = 'storage/campaigns/' . $campaignId . '/source.csv';
        $newSegmentRef = json_encode([
            'path'           => $relPath,
            'contact_column' => $contactColumn,
        ], JSON_UNESCAPED_UNICODE);

        $updateStmt = $db->prepare('
            UPDATE campaigns
            SET segment_ref = :segment_ref, total_recipients = :total_recipients
            WHERE id = :id
        ');
        $updateStmt->bindValue(':segment_ref',      $newSegmentRef, PDO::PARAM_STR);
        $updateStmt->bindValue(':total_recipients', $recipientCount, PDO::PARAM_INT);
        $updateStmt->bindValue(':id',               $campaignId,    PDO::PARAM_INT);
        $updateStmt->execute();

        Logger::info(sprintf(
            '[KAMPANYA_OLUŞTUR] Kaynak CSV kaydedildi: #%d → %s (%d işlenebilir satır, kolon: %s)',
            $campaignId,
            $sourceCsvPath,
            $recipientCount,
            $contactColumn
        ));
    }

    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($campaignStorageDir !== null) {
        campaignDeleteDirectory($campaignStorageDir);
    }
    Logger::error('[KAMPANYA_OLUŞTUR] Kampanya oluşturma rollback: ' . $e->getMessage());
    Response::error($e->getMessage(), 500);
}

// ─── Dosya Ekleri (Attachments) ───────────────────────────────────────────────
// Mimar Notu: Frontend multipart/form-data ile 'attachments[]' olarak dosya gönderir.
//             Dosyalar storage/campaigns/{id}/attachments/ dizinine kaydedilir.
//             BatchProcessor gönderim sırasında bu dizini okur.

if ($isMultipart && !empty($_FILES['attachments'])) {
    $attachDir = STORAGE_ROOT . '/campaigns/' . $campaignId . '/attachments';

    if (!is_dir($attachDir) && !mkdir($attachDir, 0775, true)) {
        Logger::error("[KAMPANYA_OLUŞTUR] Dosya eki dizini oluşturulamadı: {$attachDir}");
        $attachDir = null;
    }

    $fileCount = is_array($_FILES['attachments']['name'])
        ? count($_FILES['attachments']['name'])
        : 1;

    for ($i = 0; $i < $fileCount; $i++) {
        $tmpName  = is_array($_FILES['attachments']['tmp_name'])
            ? $_FILES['attachments']['tmp_name'][$i]
            : $_FILES['attachments']['tmp_name'];
        $origName = is_array($_FILES['attachments']['name'])
            ? $_FILES['attachments']['name'][$i]
            : $_FILES['attachments']['name'];
        $error    = is_array($_FILES['attachments']['error'])
            ? $_FILES['attachments']['error'][$i]
            : $_FILES['attachments']['error'];
        $size     = is_array($_FILES['attachments']['size'])
            ? (int) $_FILES['attachments']['size'][$i]
            : (int) $_FILES['attachments']['size'];

        if ($attachDir === null || $error !== UPLOAD_ERR_OK || empty($tmpName)) {
            Logger::warn("[KAMPANYA_OLUŞTUR] Dosya eki yüklenemedi: {$origName} (error: {$error})");
            continue;
        }

        if ($size <= 0) {
            Logger::warn("[KAMPANYA_OLUŞTUR] Boş dosya eki atlandı: {$origName}");
            continue;
        }

        // Güvenlik: dosya adını sanitize et
        $safeName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $origName);
        $destPath = $attachDir . '/' . $safeName;

        try {
            campaignPersistUploadedFile((string) $tmpName, $destPath, 'Dosya eki');
            Logger::info("[KAMPANYA_OLUŞTUR] Dosya eki kaydedildi: {$safeName}");
        } catch (\Throwable $e) {
            Logger::error("[KAMPANYA_OLUŞTUR] Dosya eki taşınamadı: {$origName} ({$e->getMessage()})");
        }
    }
}

Logger::info(sprintf(
    '[KAMPANYA_OLUŞTUR] #%d oluşturuldu. Kanal: %s, Alıcı: %d, Oluşturan: %s',
    $campaignId,
    $channel,
    $recipientCount,
    $adminId
));

// ─── Otomatik Kuyruk veya Zamanlama ───────────────────────────────────────────
// Mimar Notu: auto_send=true (default) ise kampanya oluşturulduktan hemen sonra
// CampaignQueueService ile kuyruğa alınır veya zamanlanır.
// auto_send=false ise kampanya draft kalır — frontend daha sonra send.php veya
// schedule.php endpoint'lerini çağırır.

$campaignStatus   = CampaignConstants::STATUS_DRAFT;
$logFilePath      = null;
$scheduledAtFinal = null;

if ($autoSend) {
    $service = new CampaignQueueService($db);

    // Spread config çözümleme
    $spreadConfig = null;
    if (!empty($spreadConfigRaw) && is_array($spreadConfigRaw)) {
        $sStart = trim((string) ($spreadConfigRaw['start'] ?? ''));
        $sEnd   = trim((string) ($spreadConfigRaw['end']   ?? ''));
        if ($sStart !== '' && $sEnd !== '') {
            $tsStart = strtotime($sStart);
            $tsEnd   = strtotime($sEnd);
            if ($tsStart && $tsEnd && $tsEnd > $tsStart) {
                $spreadConfig = [
                    'start' => date('Y-m-d H:i:s', $tsStart),
                    'end'   => date('Y-m-d H:i:s', $tsEnd),
                ];
            }
        }
    }

    if (is_string($scheduledDate) && $scheduledDate !== '') {
        // Zamanlanmış gönderim
        $ts = strtotime($scheduledDate);
        if ($ts !== false && $ts > time()) {
            $scheduledAtFinal = date('Y-m-d H:i:s', $ts);
            $queueResult = $service->schedule($campaignId, $scheduledAtFinal, $spreadConfig);
        } else {
            $queueResult = $service->enqueue($campaignId, $spreadConfig);
        }
    } else {
        $queueResult = $service->enqueue($campaignId, $spreadConfig);
    }

    if ($queueResult['success']) {
        $campaignStatus = $scheduledAtFinal
            ? CampaignConstants::STATUS_SCHEDULED
            : CampaignConstants::STATUS_QUEUED;
        $logFilePath = $queueResult['log_file_path'] ?? null;
    } else {
        Logger::warn("[KAMPANYA_OLUŞTUR] Kuyruk hatası: {$queueResult['message']}");
    }
}

// ─── Inline Scheduler Tetikleme ───────────────────────────────────────────────
// Mimar Notu: autoSend=true ise kampanya hemen başlatılır. Cron'a bağımlılık yok.
//             Scheduler batch oluşturur + worker spawn eder (ms seviyesinde).

if ($autoSend && $campaignStatus === CampaignConstants::STATUS_QUEUED) {
    try {
        $scheduler = new CampaignScheduler($db);
        $schedResult = $scheduler->run();
        Logger::info(sprintf(
            '[CREATE_API] Inline scheduler tetiklendi. Başlatılan: %d, Worker: %d',
            $schedResult['campaigns_started'],
            $schedResult['workers_spawned']
        ));
    } catch (\Throwable $e) {
        // Scheduler hatası API yanıtını etkilememeli — kampanya zaten oluşturuldu.
        Logger::error('[CREATE_API] Inline scheduler hatası (cron fallback devrede): ' . $e->getMessage());
    }
}

// ─── Cevap ────────────────────────────────────────────────────────────────────

http_response_code(202);
Response::success([
    'campaign_id'       => $campaignId,
    'campaign_status'   => $campaignStatus,
    'total_recipients'  => $recipientCount,
    'scheduled_at'      => $scheduledAtFinal,
    'log_file_path'     => $logFilePath,
], $autoSend
    ? "Kampanya #{$campaignId} oluşturuldu ve gönderim başlatıldı. {$recipientCount} alıcıya gönderilecek."
    : "Kampanya #{$campaignId} taslak olarak oluşturuldu. {$recipientCount} alıcı hedeflendi."
);
