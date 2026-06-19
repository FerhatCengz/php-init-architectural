<?php
/**
 * [HTTP WORKER GİRİŞ NOKTASI]
 * POST /api/cron/campaign-worker-http.php
 *
 * Amaç: exec() devre dışı bırakılmış (paylaşımlı/reseller) hosting'lerde
 *        worker'ı tetiklemek için fire-and-forget HTTP self-call hedefi.
 *        WorkerSpawner::spawnHttp() bu endpoint'i kısa cURL timeout'u ile çağırır;
 *        endpoint hemen 202 döner, FastCGI/Apache request'inden ayrılır ve
 *        BatchWorker'ı arka planda (limit yok) sonuna kadar çalıştırır.
 *
 * Güvenlik:
 *   - HMAC token (CAMPAIGN_WORKER_SECRET) + 60 sn freshness penceresi
 *   - Per-campaign flock — aynı kampanya için ikinci çağrı no-op
 *   - Sadece POST kabul edilir
 *
 * Mimar Notu:
 *   bootstrap.php'nin CLI guard'ı web isteğini engellediği için onu kullanmıyoruz.
 *   Bunun yerine cron-jobs/bootstrap.php ile aynı PUBLIC_ROOT tespit mantığını
 *   inline yapıyoruz (nested + flat deploy uyumu).
 */

// ─── Erken yanıt için output buffer'ı kontrol et ──────────────────────────────
ignore_user_abort(true);
@set_time_limit(0);
@ini_set('memory_limit', '256M');

// ─── PUBLIC_ROOT tespiti (cron-jobs/bootstrap.php ile aynı pattern) ───────────
// __DIR__ = .../public/api/cron  → grandparent = public veya proje kökü
$__here          = __DIR__;                          // .../public/api/cron veya .../api/cron
$__apiDir        = dirname($__here);                 // .../public/api veya .../api
$__publicCandidate = dirname($__apiDir);              // .../public veya .../PROJECT
if (!defined('PUBLIC_ROOT')) {
    define('PUBLIC_ROOT', $__publicCandidate);
}
if (!defined('PROJECT_ROOT')) {
    define(
        'PROJECT_ROOT',
        basename(PUBLIC_ROOT) === 'public' ? dirname(PUBLIC_ROOT) : PUBLIC_ROOT
    );
}
if (!defined('STORAGE_ROOT')) {
    define('STORAGE_ROOT', PUBLIC_ROOT . '/storage');
}
unset($__here, $__apiDir, $__publicCandidate);

// ─── Temel bağımlılıklar ──────────────────────────────────────────────────────
require_once PUBLIC_ROOT . '/vendor/autoload.php';
require_once PUBLIC_ROOT . '/helpers/EnvLoader.php';
require_once PUBLIC_ROOT . '/helpers/Logger.php';
require_once PUBLIC_ROOT . '/db/DbConnection.php';

EnvLoader::load(PUBLIC_ROOT . '/.env');

// ─── Method kontrolü ──────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo 'Method Not Allowed';
    exit;
}

// ─── HMAC doğrulama ───────────────────────────────────────────────────────────
$campaignId = isset($_POST['campaign']) ? (int) $_POST['campaign'] : 0;
$ts         = isset($_POST['ts'])       ? (int) $_POST['ts']       : 0;
$token      = (string) ($_POST['token'] ?? '');

$secret = (string) EnvLoader::get('CAMPAIGN_WORKER_SECRET', '');

if ($campaignId <= 0 || $ts <= 0 || $token === '' || $secret === '') {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

if (abs(time() - $ts) > 60) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

$expected = hash_hmac('sha256', $campaignId . '|' . $ts, $secret);
if (!hash_equals($expected, $token)) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

// ─── 202 yanıtla ve detach ol ─────────────────────────────────────────────────
http_response_code(202);
header('Content-Type: text/plain; charset=UTF-8');
header('Content-Length: 0');
header('Connection: close');

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    // Apache mod_php fallback: response'u flush et, client bağlantısını kopar.
    @ob_end_flush();
    @flush();
}

// ─── Per-campaign flock — duplicate worker'ı önle ─────────────────────────────
$lockDir = STORAGE_ROOT . '/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lockPath = $lockDir . '/campaign-' . $campaignId . '.lock';
$lockFp   = @fopen($lockPath, 'c');
if ($lockFp === false) {
    Logger::error("[WORKER_HTTP] Kilit dosyası açılamadı: {$lockPath}. Kampanya #{$campaignId}");
    exit(1);
}
if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    // Aynı kampanya için zaten bir worker çalışıyor — no-op.
    Logger::info("[WORKER_HTTP] Kampanya #{$campaignId} için worker zaten aktif. Atlanıyor.");
    fclose($lockFp);
    exit(0);
}

// ─── Worker modüllerini yükle ─────────────────────────────────────────────────
// MasterData entegrasyonu (masterdata_filtered segment tipi için)
require_once PUBLIC_ROOT . '/services/MasterDataTokenManager.php';
require_once PUBLIC_ROOT . '/services/MasterDataCampaignHelper.php';

require_once PUBLIC_ROOT . '/cron-jobs/Campaign/CampaignConstants.php';
require_once PUBLIC_ROOT . '/cron-jobs/Campaign/JsonlLogger.php';
require_once PUBLIC_ROOT . '/cron-jobs/Campaign/SegmentQueryValidator.php';
require_once PUBLIC_ROOT . '/cron-jobs/Campaign/BatchClaimer.php';
require_once PUBLIC_ROOT . '/cron-jobs/Campaign/BatchProcessor.php';
require_once PUBLIC_ROOT . '/cron-jobs/Campaign/BatchWorker.php';

Logger::info(sprintf(
    '[WORKER_HTTP] HTTP-spawn worker başlatıldı. Kampanya: #%d, SAPI: %s',
    $campaignId,
    php_sapi_name()
));

try {
    $db     = DbConnection::getInstance()->getConnection();
    $worker = new BatchWorker($db);
    $worker->run($campaignId);  // limit yok — tüm batch'ler bitene kadar
} catch (\Throwable $e) {
    Logger::error(sprintf(
        '[WORKER_HTTP] Worker çöktü. Kampanya: #%d, Hata: %s',
        $campaignId,
        $e->getMessage()
    ));
} finally {
    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
    @unlink($lockPath);
}

Logger::info(sprintf('[WORKER_HTTP] Worker tamamlandı. Kampanya: #%d', $campaignId));
