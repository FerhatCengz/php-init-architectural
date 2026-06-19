<?php
/**
 * [API: LOG DOSYASI OKUMA]
 * GET /api/admin/logs/read
 *
 * Belirtilen log dosyasını filtreli ve sayfalı olarak döner.
 *
 * Query Params:
 *   file    string  Relatif dosya yolu (list.php'nin döndürdüğü path değeri)
 *   level   string  Filtre: all | error | warn | info (default: all)
 *   search  string  Keyword arama (case-insensitive)
 *   limit   int     Maksimum satır (default: 300, max: 2000)
 *   tail    bool    true → dosya sonundan oku (default: true)
 *
 * Güvenlik:
 *   - Path traversal koruması: izin verilen dizinler dışına çıkılamaz
 *   - Yalnızca audit.read yetkili adminler erişebilir
 *
 * Response entry formatı (birleştirilmiş):
 * {
 *   "ts":      "2026-05-14T14:30:00+03:00",
 *   "level":   "ERROR",
 *   "message": "Açıklama",
 *   "data":    { ... }   // JSONL ise ek alanlar
 * }
 */

require_once __DIR__ . '/../../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// ─── Yetki ───────────────────────────────────────────────────────────────────

AuthMiddleware::requireAdminPermission('audit.read');

// ─── Yol Sabitleri ────────────────────────────────────────────────────────────

$publicRoot  = realpath(__DIR__ . '/../../../');
$storageRoot = $publicRoot . '/storage';

$allowedDirs = [
    $publicRoot . '/logs',
    $storageRoot . '/logs/campaigns',
];

// ─── Parametreler ─────────────────────────────────────────────────────────────

$relPath = trim((string) ($_GET['file'] ?? ''));
$level   = strtolower(trim((string) ($_GET['level'] ?? 'all')));
$search  = trim((string) ($_GET['search'] ?? ''));
$limit   = min(2000, max(1, (int) ($_GET['limit'] ?? 300)));
$tail    = ($_GET['tail'] ?? 'true') !== 'false';

if ($relPath === '') {
    Response::error('file parametresi zorunludur.', 422);
    exit;
}

if (!in_array($level, ['all', 'error', 'warn', 'info'], true)) {
    $level = 'all';
}

// ─── Path Güvenliği ───────────────────────────────────────────────────────────

// Relatif yolu mutlak yola çevir (publicRoot prefix'i ekle)
$absolutePath = realpath($publicRoot . '/' . $relPath);

if ($absolutePath === false) {
    Response::error('Dosya bulunamadı.', 404);
    exit;
}

// İzin verilen dizinler dışına çıkmayı engelle (directory traversal)
$inAllowedDir = false;
foreach ($allowedDirs as $allowed) {
    if (str_starts_with($absolutePath, $allowed . '/') || $absolutePath === $allowed) {
        $inAllowedDir = true;
        break;
    }
}

if (!$inAllowedDir) {
    Response::error('Bu dosyaya erişim izniniz yok.', 403);
    exit;
}

if (!is_file($absolutePath) || !is_readable($absolutePath)) {
    Response::error('Dosya okunamıyor.', 404);
    exit;
}

// ─── Dosya Tipi Tespiti ───────────────────────────────────────────────────────

$ext = pathinfo($absolutePath, PATHINFO_EXTENSION);
$isJsonl = ($ext === 'jsonl');

// ─── Okuma ───────────────────────────────────────────────────────────────────

/**
 * App .log satırını parse et.
 * Format: [HH:MM:SS] [LEVEL] message {json_context?}
 */
function parseAppLogLine(string $line): ?array
{
    $line = rtrim($line);
    if ($line === '') {
        return null;
    }

    // [14:30:00] [ERROR] Mesaj {"key":"val"}
    if (preg_match('/^\[(\d{2}:\d{2}:\d{2})\]\s*\[([A-Z]+)\]\s*(.*)$/', $line, $m)) {
        $timeStr = $m[1];
        $level   = strtoupper($m[2]);
        $rest    = trim($m[3]);

        // Context JSON'ını mesajdan ayır
        $message = $rest;
        $data    = null;
        if (preg_match('/^(.*?)(\{.*\})\s*$/', $rest, $jm)) {
            $decoded = json_decode($jm[2], true);
            if (is_array($decoded)) {
                $message = trim($jm[1]);
                $data    = $decoded;
            }
        }

        return [
            'ts'      => date('c', strtotime($timeStr)),
            'level'   => $level,
            'message' => $message,
            'data'    => $data,
        ];
    }

    // Parse edilemeyen satır — ham metin olarak döndür
    return [
        'ts'      => null,
        'level'   => 'INFO',
        'message' => $line,
        'data'    => null,
    ];
}

/**
 * JSONL satırını birleştirilmiş formata dönüştür.
 */
function parseJsonlLine(string $line): ?array
{
    $line = trim($line);
    if ($line === '') {
        return null;
    }

    $data = json_decode($line, true);
    if (!is_array($data)) {
        return [
            'ts'      => null,
            'level'   => 'INFO',
            'message' => $line,
            'data'    => null,
        ];
    }

    // action varsa message olarak kullan; yoksa varsa msg alanını
    $message = $data['msg'] ?? $data['action'] ?? '';
    unset($data['ts'], $data['level'], $data['action'], $data['msg']);

    return [
        'ts'      => $data['ts'] ?? null,
        'level'   => strtoupper($data['level'] ?? 'INFO'),
        'message' => $message,
        'data'    => empty($data) ? null : $data,
    ];
}

/**
 * Satırın filtreden geçip geçmediğini kontrol et.
 */
function passesFilter(array $entry, string $level, string $search): bool
{
    // Level filtresi
    if ($level !== 'all') {
        $entryLevel = strtolower($entry['level']);
        if ($level === 'error' && $entryLevel !== 'error') {
            return false;
        }
        if ($level === 'warn' && $entryLevel !== 'warn' && $entryLevel !== 'warning') {
            return false;
        }
        if ($level === 'info' && $entryLevel !== 'info' && $entryLevel !== 'debug') {
            return false;
        }
    }

    // Keyword arama
    if ($search !== '') {
        $haystack = strtolower($entry['message'] . ' ' . json_encode($entry['data'], JSON_UNESCAPED_UNICODE));
        if (strpos($haystack, strtolower($search)) === false) {
            return false;
        }
    }

    return true;
}

// Dosyayı satır satır oku — tail modunda sondan başla
$allLines = [];
$fp = fopen($absolutePath, 'r');
if ($fp === false) {
    Response::error('Dosya açılamadı.', 500);
    exit;
}

// Tüm satırları tara (büyük dosyalarda son 3MB ile sınırla)
$fileSize = filesize($absolutePath);
$maxRead  = 3 * 1024 * 1024;

if ($fileSize > $maxRead && $tail) {
    fseek($fp, -$maxRead, SEEK_END);
    fgets($fp); // yarım satırı atla
}

while (($line = fgets($fp)) !== false) {
    $entry = $isJsonl ? parseJsonlLine($line) : parseAppLogLine($line);
    if ($entry === null) {
        continue;
    }
    if (passesFilter($entry, $level, $search)) {
        $allLines[] = $entry;
    }
}
fclose($fp);

$totalFiltered = count($allLines);

// Tail modunda son $limit satırı döndür
if ($tail && $totalFiltered > $limit) {
    $allLines = array_slice($allLines, -$limit);
}

// Normal modda ilk $limit satırı döndür
if (!$tail && $totalFiltered > $limit) {
    $allLines = array_slice($allLines, 0, $limit);
}

// ─── Yanıt ───────────────────────────────────────────────────────────────────

Response::success([
    'file'           => basename($absolutePath),
    'type'           => $isJsonl ? 'jsonl' : 'app',
    'size_bytes'     => $fileSize,
    'total_filtered' => $totalFiltered,
    'returned'       => count($allLines),
    'limit'          => $limit,
    'tail'           => $tail,
    'entries'        => $allLines,
]);
