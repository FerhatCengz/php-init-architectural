<?php
/**
 * Admin e-posta gönderim endpoint'i.
 *
 * Dosya eklemek için Content-Type: multipart/form-data kullanılmalıdır.
 * Dosya yoksa application/json da kabul edilir.
 *
 * FORM ALANLARI (multipart):
 *   to         — Alıcı e-posta adresi (zorunlu)
 *   subject    — Konu (zorunlu)
 *   body       — HTML içerik (zorunlu)
 *   from_name  — Gönderici adı override (opsiyonel)
 *   from_email — Gönderici e-posta override (opsiyonel)
 *   driver     — Sağlayıcı override, ör. 'aws' | 'elastic' (opsiyonel)
 *
 * DOSYA ALANI (opsiyonel):
 *   attachments[] — Birden fazla dosya gönderilebilir
 *                   Desteklenen: PDF, resim, Word, Excel, metin dosyaları
 *                   Maks. boyut: dosya başına 10 MB, toplam 25 MB
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/Mail/MailManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.mailSend');

// ─── Girdi Okuma ─────────────────────────────────────────────────────────────
// multipart/form-data ise $_POST + $_FILES kullan; aksi hâlde JSON.
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$isMultipart = str_contains($contentType, 'multipart/form-data');

$input   = $isMultipart ? $_POST : getJsonInput();
$to      = trim($input['to']      ?? '');
$subject = trim($input['subject'] ?? '');
$body    = $input['body']         ?? '';

// ─── Zorunlu Alan Doğrulaması ─────────────────────────────────────────────────
if ($to === '') {
    Response::error('"to" alanı zorunludur.', 422);
}
if ($subject === '') {
    Response::error('"subject" alanı zorunludur.', 422);
}
if ($body === '') {
    Response::error('"body" alanı zorunludur.', 422);
}
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    Response::error('Geçersiz e-posta adresi.', 422);
}

// ─── Gönderici Override Seçenekleri ─────────────────────────────────────────
$options = [];
if (!empty($input['from_name']))  $options['fromName']  = $input['from_name'];
if (!empty($input['from_email'])) $options['fromEmail'] = $input['from_email'];

// ─── Ek Dosya İşleme ─────────────────────────────────────────────────────────
if ($isMultipart && !empty($_FILES['attachments'])) {
    $files = normalizeFilesArray($_FILES['attachments']);
    $attachments = [];
    $totalSize   = 0;

    foreach ($files as $file) {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            Response::error(uploadErrorMessage($file['error'], $file['name']), 422);
        }

        $totalSize += $file['size'];
        if ($file['size'] > 10 * 1024 * 1024) {
            Response::error("'{$file['name']}' dosyası 10 MB sınırını aşıyor.", 422);
        }
        if ($totalSize > 25 * 1024 * 1024) {
            Response::error('Toplam ek dosya boyutu 25 MB sınırını aşıyor.', 422);
        }

        $mime = detectMime($file['tmp_name'], $file['name']);
        if (!isAllowedMime($mime)) {
            Response::error("'{$file['name']}' dosya türüne izin verilmiyor ($mime).", 422);
        }

        $attachments[] = [
            'path' => $file['tmp_name'],
            'name' => $file['name'],
            'mime' => $mime,
        ];
    }

    if (!empty($attachments)) {
        $options['attachments'] = $attachments;
    }
}

// ─── Gönderim ─────────────────────────────────────────────────────────────────
$mail   = new MailManager(resolveDriverName($input));
$result = $mail->send($to, $subject, $body, $options);

if (!$result['success']) {
    Response::error($result['error'] ?? 'E-posta gönderilemedi.', 502, $result);
}

Response::success($result, 'E-posta başarıyla gönderildi.');

// ─── Yardımcı Fonksiyonlar ───────────────────────────────────────────────────

/**
 * PHP'nin çoklu dosya yükleme dizisini [['name','tmp_name','error','size'], ...] formatına çevirir.
 */
function normalizeFilesArray(array $files): array
{
    // Tek dosya: name string; çoklu: name array
    if (is_array($files['name'])) {
        $normalized = [];
        foreach ($files['name'] as $i => $name) {
            $normalized[] = [
                'name'     => $name,
                'tmp_name' => $files['tmp_name'][$i],
                'error'    => $files['error'][$i],
                'size'     => $files['size'][$i],
            ];
        }
        return $normalized;
    }

    return [
        [
            'name'     => $files['name'],
            'tmp_name' => $files['tmp_name'],
            'error'    => $files['error'],
            'size'     => $files['size'],
        ]
    ];
}

/**
 * MIME türünü finfo ile tespit eder; başarısız olursa $_FILES'taki türü fallback kullanır.
 */
function detectMime(string $tmpPath, string $originalName): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);
        if ($mime && $mime !== 'application/octet-stream') {
            return $mime;
        }
    }

    // finfo sonuç vermezse uzantıdan tahmin et
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $map = [
        'pdf'  => 'application/pdf',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv',
        'zip'  => 'application/zip',
    ];

    return $map[$ext] ?? 'application/octet-stream';
}

/**
 * Güvenli MIME türü kontrolü.
 */
function isAllowedMime(string $mime): bool
{
    static $allowed = [
        'application/pdf',
        'image/png', 'image/jpeg', 'image/gif', 'image/webp',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain', 'text/csv',
        'application/zip',
        'application/octet-stream',
    ];

    return in_array($mime, $allowed, true);
}

/**
 * PHP upload hata kodunu okunabilir mesaja çevirir.
 */
function uploadErrorMessage(int $code, string $name): string
{
    $messages = [
        UPLOAD_ERR_INI_SIZE   => "'$name' php.ini upload_max_filesize sınırını aşıyor.",
        UPLOAD_ERR_FORM_SIZE  => "'$name' formda belirtilen MAX_FILE_SIZE sınırını aşıyor.",
        UPLOAD_ERR_PARTIAL    => "'$name' dosyası yalnızca kısmen yüklendi.",
        UPLOAD_ERR_NO_FILE    => "'$name' için dosya gönderilmedi.",
        UPLOAD_ERR_NO_TMP_DIR => 'Geçici klasör bulunamadı.',
        UPLOAD_ERR_CANT_WRITE => 'Dosya diske yazılamadı.',
        UPLOAD_ERR_EXTENSION  => 'PHP uzantısı dosya yüklemeyi durdurdu.',
    ];

    return $messages[$code] ?? "'$name' yüklenirken bilinmeyen hata ($code).";
}
