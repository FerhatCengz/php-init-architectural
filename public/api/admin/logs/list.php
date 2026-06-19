<?php
/**
 * [API: CRON LOG DOSYALARI LİSTESİ]
 * GET /api/admin/logs/list
 *
 * Sisteme ait tüm cron log dosyalarını döner. 3 grup:
 *   - app   : public/logs/app-YYYY-MM-DD.log (Logger::info/error çıktıları)
 *   - mail  : public/logs/mail-YYYY-MM-DD.jsonl (mail job logları)
 *   - campaign : storage/logs/campaigns/*.jsonl (kampanya bazlı JSONL loglar)
 *
 * Güvenlik: Yalnızca audit.read yetkili adminler erişebilir.
 *           Dosya yolları sadece izin verilen dizinlerden okunur.
 *
 * Response (200):
 * {
 *   "status": "success",
 *   "data": {
 *     "groups": [
 *       {
 *         "type": "app",
 *         "label": "Uygulama Logları",
 *         "files": [
 *           {
 *             "name": "app-2026-05-14.log",
 *             "path": "public/logs/app-2026-05-14.log",
 *             "type": "app",
 *             "size_bytes": 12400,
 *             "modified_at": "2026-05-14T14:30:00+03:00",
 *             "error_count": 3,
 *             "warn_count": 1
 *           }
 *         ]
 *       }
 *     ]
 *   }
 * }
 */

require_once __DIR__ . '/../../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// ─── Yetki ───────────────────────────────────────────────────────────────────

AuthMiddleware::requireAdminPermission('audit.read');

// ─── Yol Sabitleri ────────────────────────────────────────────────────────────

$publicRoot  = realpath(__DIR__ . '/../../../');      // public/
$storageRoot = $publicRoot . '/storage';
$logsRoot    = $publicRoot . '/logs';
$campaignDir = $storageRoot . '/logs/campaigns';

// ─── Yardımcılar ──────────────────────────────────────────────────────────────

/**
 * Tek bir log dosyasının meta verisini çıkarır.
 * App (.log) ve JSONL (.jsonl) formatlarını destekler.
 * Büyük dosyalarda count için son 5000 satırı tarar (performans dengesi).
 */
function buildFileMeta(string $absolutePath, string $type, string $publicRoot): array
{
    $name     = basename($absolutePath);
    $relPath  = ltrim(str_replace($publicRoot, '', $absolutePath), '/');
    $size     = filesize($absolutePath);
    $modified = date('c', filemtime($absolutePath));

    // Hızlı hata/uyarı sayımı — büyük dosyalarda sona doğru yürü
    [$errorCount, $warnCount] = countLevels($absolutePath, $type);

    return [
        'name'        => $name,
        'path'        => $relPath,
        'type'        => $type,
        'size_bytes'  => $size,
        'modified_at' => $modified,
        'error_count' => $errorCount,
        'warn_count'  => $warnCount,
    ];
}

/**
 * Dosyadaki ERROR ve WARN sayısını döndürür.
 * Performans için son 10.000 satır tarıyor.
 */
function countLevels(string $path, string $type): array
{
    $errors = 0;
    $warns  = 0;

    $fp = @fopen($path, 'r');
    if ($fp === false) {
        return [0, 0];
    }

    // Büyük dosyalar için son ~500KB oku
    $maxBytes = 512 * 1024;
    $size = filesize($path);
    if ($size > $maxBytes) {
        fseek($fp, -$maxBytes, SEEK_END);
        fgets($fp); // ilk yarım satırı atla
    }

    if ($type === 'app') {
        while (($line = fgets($fp)) !== false) {
            if (strpos($line, '[ERROR]') !== false) {
                $errors++;
            } elseif (strpos($line, '[WARNING]') !== false || strpos($line, '[WARN]') !== false) {
                $warns++;
            }
        }
    } else {
        // JSONL
        while (($line = fgets($fp)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $data = json_decode($line, true);
            if (!is_array($data)) {
                continue;
            }
            $level = strtoupper($data['level'] ?? '');
            if ($level === 'ERROR') {
                $errors++;
            } elseif ($level === 'WARN' || $level === 'WARNING') {
                $warns++;
            }
        }
    }

    fclose($fp);
    return [$errors, $warns];
}

/**
 * Belirtilen dizindeki log dosyalarını değiştirilme tarihine göre sırala.
 * @param string $dir Klasör yolu
 * @param string $pattern Glob deseni
 * @param string $type Log tipi
 */
function scanLogDir(string $dir, string $pattern, string $type, string $publicRoot): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $files = glob($dir . '/' . $pattern);
    if (!$files) {
        return [];
    }

    // En yeniden en eskiye sırala
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));

    $result = [];
    foreach ($files as $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        $result[] = buildFileMeta($path, $type, $publicRoot);
    }

    return $result;
}

// ─── Dosyaları Tara ───────────────────────────────────────────────────────────

$appFiles      = scanLogDir($logsRoot,    'app-*.log',   'app',      $publicRoot);
$mailFiles     = scanLogDir($logsRoot,    'mail-*.jsonl', 'mail',    $publicRoot);
$campaignFiles = scanLogDir($campaignDir, '*.jsonl',     'campaign', $publicRoot);

// ─── Yanıt ───────────────────────────────────────────────────────────────────

Response::success([
    'groups' => [
        [
            'type'  => 'app',
            'label' => 'Uygulama Logları',
            'files' => $appFiles,
        ],
        [
            'type'  => 'campaign',
            'label' => 'Kampanya Logları',
            'files' => $campaignFiles,
        ],
        [
            'type'  => 'mail',
            'label' => 'Mail Job Logları',
            'files' => $mailFiles,
        ],
    ],
]);
