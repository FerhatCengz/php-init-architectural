<?php
/**
 * ============================================================================
 * KAMPANYA ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Aday sorgu oluşturma, değişken çözümleme ve SMS mesaj yapılandırması
 * tek yerde toplandı. create.php ve test-send.php bu yardımcıları kullanır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../students/_helpers.php';

// ─── Driver adı çözümleme ─────────────────────────────────────────────────────

/**
 * Frontend provider string → SMS/mail driver anahtarına çevirir.
 * 'INTERAKTIF SMS' → 'interaktif', 'AMAZON SES' → 'aws', 'ELASTIC EMAIL' → 'elastic'
 */
function resolveCampaignDriver(string $provider): ?string
{
    static $map = [
        'INTERAKTIF SMS' => 'interaktif',
        'AMAZON SES'     => 'aws',
        'ELASTIC EMAIL'  => 'elastic',
    ];
    return $map[strtoupper(trim($provider))] ?? null;
}

// ─── Aday sorgu yardımcıları ──────────────────────────────────────────────────

/**
 * Kampanya filtrelerinden SQL WHERE koşulları ve binding'ler oluşturur.
 * students/list.php ile aynı filtre mantığını kullanır (DRY ihlali kabul: izolasyon daha önemli).
 *
 * @param array  $filters   segment_ref.filters (CampaignAudienceFilters şeması)
 * @param string $source    'platform' | 'external'
 * @return array ['where' => string[], 'bindings' => array]
 */
function buildCampaignFilterConditions(array $filters, string $source): array
{
    $alias    = $source === 'external' ? 'ec' : 'c';
    $where    = [];
    $bindings = [];

    $multiFields = ['gender', 'university', 'department', 'grade'];
    foreach ($multiFields as $field) {
        $values = array_filter(array_map('trim', (array) ($filters[$field] ?? [])));
        if (!empty($values)) {
            addAdminStudentInFilter($where, $bindings, "{$alias}.{$field}", "f_{$field}", $values);
        }
    }

    $createdAtStart = trim((string) ($filters['createdAtStart'] ?? ''));
    $createdAtEnd   = trim((string) ($filters['createdAtEnd']   ?? ''));

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdAtStart)) {
        $where[] = "{$alias}.created_at >= :createdAtStart";
        $bindings[':createdAtStart'] = $createdAtStart . ' 00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdAtEnd)) {
        $where[] = "{$alias}.created_at <= :createdAtEnd";
        $bindings[':createdAtEnd'] = $createdAtEnd . ' 23:59:59';
    }

    if ($source === 'platform') {
        $gyStart = trim((string) ($filters['graduationYearStart'] ?? ''));
        $gyEnd   = trim((string) ($filters['graduationYearEnd']   ?? ''));
        if ($gyStart !== '' && ctype_digit($gyStart)) {
            $where[] = 'c.graduation_year >= :gyStart';
            $bindings[':gyStart'] = (int) $gyStart;
        }
        if ($gyEnd !== '' && ctype_digit($gyEnd)) {
            $where[] = 'c.graduation_year <= :gyEnd';
            $bindings[':gyEnd'] = (int) $gyEnd;
        }

        $resumeStatus = trim((string) ($filters['resumeStatus'] ?? ''));
        if ($resumeStatus === 'exists') {
            $where[] = "(c.resume_url IS NOT NULL AND c.resume_url <> '')";
        } elseif ($resumeStatus === 'missing') {
            $where[] = "(c.resume_url IS NULL OR c.resume_url = '')";
        }
    }

    if ($source === 'external') {
        $sourceLabel = trim((string) ($filters['sourceLabel'] ?? ''));
        $company     = trim((string) ($filters['company']      ?? ''));
        if ($sourceLabel !== '') {
            $where[] = 'ec.source_label LIKE :filterSourceLabel';
            $bindings[':filterSourceLabel'] = '%' . $sourceLabel . '%';
        }
        if ($company !== '') {
            $where[] = '(co.name LIKE :filterCompanyName OR co.slug LIKE :filterCompanySlug)';
            $bindings[':filterCompanyName'] = '%' . $company . '%';
            $bindings[':filterCompanySlug'] = '%' . $company . '%';
        }
    }

    return ['where' => $where, 'bindings' => $bindings];
}

/**
 * 'all_filtered' modunda aday listesini çeker.
 * Filtreleri uygular; excluded_ids varsa NOT IN ile dışarıda bırakır.
 * excludeEmails/excludePhones ile toplu e-posta/telefon bazlı hariç tutma desteklenir.
 * Limit: 50.000 (bellek güvencesi).
 *
 * @return array Aday satırları [['id','firstName','lastName','email','phone','university','department','grade'], ...]
 */
function fetchAllFilteredCandidates(PDO $db, string $source, array $filters, array $excludedIds, int $limit = 50000, array $excludeEmails = [], array $excludePhones = []): array
{
    $alias    = $source === 'external' ? 'ec' : 'c';
    $result   = buildCampaignFilterConditions($filters, $source);
    $where    = $result['where'];
    $bindings = $result['bindings'];

    // NOT IN excluded_ids (ID bazlı)
    if (!empty($excludedIds)) {
        $placeholders = [];
        foreach ($excludedIds as $i => $id) {
            $key = ':excl' . $i;
            $placeholders[] = $key;
            $bindings[$key] = $id;
        }
        $where[] = "{$alias}.id NOT IN (" . implode(', ', $placeholders) . ')';
    }

    // NOT IN exclude_emails (e-posta bazlı toplu hariç tutma)
    if (!empty($excludeEmails)) {
        $cleanEmails = array_values(array_filter(array_map(static fn($e) => strtolower(trim((string) $e)), $excludeEmails)));
        if (!empty($cleanEmails)) {
            $phs = [];
            foreach ($cleanEmails as $i => $em) {
                $key = ':xem' . $i;
                $phs[] = $key;
                $bindings[$key] = $em;
            }
            $where[] = "LOWER({$alias}.email) NOT IN (" . implode(', ', $phs) . ')';
        }
    }

    // NOT IN exclude_phones (telefon bazlı toplu hariç tutma)
    if (!empty($excludePhones)) {
        $cleanPhones = array_values(array_filter(array_map(static fn($p) => trim((string) $p), $excludePhones)));
        if (!empty($cleanPhones)) {
            $phs = [];
            foreach ($cleanPhones as $i => $ph) {
                $key = ':xph' . $i;
                $phs[] = $key;
                $bindings[$key] = $ph;
            }
            $where[] = "{$alias}.phone NOT IN (" . implode(', ', $phs) . ')';
        }
    }

    $whereClause = empty($where) ? '1=1' : implode(' AND ', $where);

    if ($source === 'external') {
        $sql = "
            SELECT ec.id, ec.first_name AS firstName, ec.last_name AS lastName,
                   ec.email, ec.phone, ec.university, ec.department, ec.grade
            FROM external_candidates ec
            INNER JOIN companies co ON co.id = ec.company_id
            WHERE {$whereClause}
            ORDER BY ec.created_at DESC
            LIMIT {$limit}
        ";
    } else {
        $sql = "
            SELECT c.id, c.first_name AS firstName, c.last_name AS lastName,
                   c.email, c.phone, c.university, c.department, c.grade
            FROM candidates c
            WHERE {$whereClause}
            ORDER BY c.created_at DESC
            LIMIT {$limit}
        ";
    }

    $stmt = $db->prepare($sql);
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * MasterData manuel seçimi için frontend'den gelen candidates_data dizisini doğrular ve döner.
 * DB sorgusu yapılmaz — veri frontend tarafından sağlanır (MasterData API'sinde ID'ye göre
 * sorgulama uç noktası bulunmadığından).
 */
function fetchMasterDataCandidates(array $candidatesData, array $candidateIds): array
{
    if (empty($candidatesData)) {
        return [];
    }

    $allowed = array_flip($candidateIds);
    $result  = [];

    foreach ($candidatesData as $c) {
        if (!is_array($c)) {
            continue;
        }
        $id = (string) ($c['id'] ?? '');
        if ($id === '' || !isset($allowed[$id])) {
            continue;
        }
        $email = strtolower(trim((string) ($c['email'] ?? '')));
        if ($email === '') {
            continue; // E-posta olmayan aday gönderime dahil edilemez
        }
        $result[] = [
            'id'         => $id,
            'firstName'  => (string) ($c['firstName']  ?? ''),
            'lastName'   => (string) ($c['lastName']   ?? ''),
            'email'      => $email,
            'phone'      => (string) ($c['phone']      ?? ''),
            'university' => (string) ($c['university'] ?? ''),
            'department' => (string) ($c['department'] ?? ''),
            'grade'      => (string) ($c['grade']      ?? ''),
            'source'     => 'masterdata',
        ];
    }

    return $result;
}

/**
 * 'manual' modunda belirli ID'lerdeki adayları çeker.
 */
function fetchManualCandidates(PDO $db, string $source, array $candidateIds, int $limit = 50000): array
{
    if (empty($candidateIds)) {
        return [];
    }

    $placeholders = [];
    $bindings     = [];
    foreach ($candidateIds as $i => $id) {
        $key = ':cid' . $i;
        $placeholders[] = $key;
        $bindings[$key] = $id;
    }
    $inClause = implode(', ', $placeholders);

    if ($source === 'external') {
        $sql = "
            SELECT ec.id, ec.first_name AS firstName, ec.last_name AS lastName,
                   ec.email, ec.phone, ec.university, ec.department, ec.grade
            FROM external_candidates ec
            WHERE ec.id IN ({$inClause})
            LIMIT {$limit}
        ";
    } else {
        $sql = "
            SELECT c.id, c.first_name AS firstName, c.last_name AS lastName,
                   c.email, c.phone, c.university, c.department, c.grade
            FROM candidates c
            WHERE c.id IN ({$inClause})
            LIMIT {$limit}
        ";
    }

    $stmt = $db->prepare($sql);
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ─── Ek dosya işleme ─────────────────────────────────────────────────────────

/**
 * Kampanya e-postaları için multipart ek dosyaları MailManager formatına çevirir.
 * Dosya path'leri PHP request süresi boyunca geçerli tmp dosyalarıdır; mail gönderimi aynı request içinde yapılır.
 */
function processCampaignUploadedAttachments(array $filesInput): array
{
    if (empty($filesInput)) {
        return [];
    }

    $files       = normalizeCampaignUploadedFiles($filesInput);
    $attachments = [];
    $totalSize   = 0;

    foreach ($files as $file) {
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            Response::error(campaignUploadErrorMessage((int) $file['error'], (string) $file['name']), 422);
        }

        $size = (int) $file['size'];
        $totalSize += $size;
        if ($size <= 0) {
            Response::error("'{$file['name']}' dosyası boş görünüyor. Lütfen dosyayı tekrar seçin.", 422);
        }
        if ($size > 10 * 1024 * 1024) {
            Response::error("'{$file['name']}' dosyası 10 MB sınırını aşıyor.", 422);
        }
        if ($totalSize > 25 * 1024 * 1024) {
            Response::error('Toplam ek dosya boyutu 25 MB sınırını aşıyor.', 422);
        }
        if (empty($file['tmp_name']) || !is_readable((string) $file['tmp_name'])) {
            Response::error("'{$file['name']}' geçici dosyası okunamadı. Lütfen tekrar yükleyin.", 422);
        }

        $mime = detectCampaignAttachmentMime((string) $file['tmp_name'], (string) $file['name']);
        if (!isAllowedCampaignAttachmentMime($mime)) {
            Response::error("'{$file['name']}' dosya türüne izin verilmiyor ($mime).", 422);
        }

        $attachments[] = [
            'path' => $file['tmp_name'],
            'name' => $file['name'],
            'mime' => $mime,
        ];
    }

    return $attachments;
}

function normalizeCampaignUploadedFiles(array $files): array
{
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

    return [[
        'name'     => $files['name'],
        'tmp_name' => $files['tmp_name'],
        'error'    => $files['error'],
        'size'     => $files['size'],
    ]];
}

function detectCampaignAttachmentMime(string $tmpPath, string $originalName): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);
        if ($mime && $mime !== 'application/octet-stream') {
            return $mime;
        }
    }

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

function isAllowedCampaignAttachmentMime(string $mime): bool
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

function campaignUploadErrorMessage(int $code, string $name): string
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

// ─── Multipart payload doğrulama ─────────────────────────────────────────────

function campaignIniSizeToBytes(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }

    $unit = strtolower(substr($value, -1));
    $number = (float) $value;

    return match ($unit) {
        'g' => (int) ($number * 1024 * 1024 * 1024),
        'm' => (int) ($number * 1024 * 1024),
        'k' => (int) ($number * 1024),
        default => (int) $number,
    };
}

function campaignReadMultipartPayload(string $fieldName, string $label): array
{
    if (!isset($_POST[$fieldName]) || trim((string) $_POST[$fieldName]) === '') {
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $postMaxBytes  = campaignIniSizeToBytes((string) ini_get('post_max_size'));

        if ($postMaxBytes > 0 && $contentLength > $postMaxBytes) {
            Response::error(
                "{$label} isteği sunucu boyut limitini aşıyor. post_max_size=" . ini_get('post_max_size') . ', content_length=' . $contentLength . ' byte.',
                413
            );
        }

        Response::error("{$label} payload alanı alınamadı. Lütfen isteği multipart/form-data içinde '{$fieldName}' alanıyla gönderin.", 422);
    }

    $payload = json_decode((string) $_POST[$fieldName], true);
    if (!is_array($payload)) {
        Response::error("Geçersiz {$label} payload JSON formatı: " . json_last_error_msg(), 422);
    }

    return $payload;
}

// ─── Değişken çözümleme ───────────────────────────────────────────────────────

/**
 * Template içindeki değişkenleri aday verileriyle değiştirir.
 * File kaynağı testlerinde candidate.variables içindeki ham kolon adları da desteklenir.
 * Aday verisi boşsa fallback kullanılır.
 *
 * @param string $template        Mesaj şablonu ({{ad}} gibi değişkenler içerir)
 * @param array  $candidate       ['firstName', 'lastName', 'email', 'phone', 'university', 'department', 'grade', 'variables']
 * @param array  $fallbacks       ['ad' => '...', 'soyad' => '...', ...]
 * @return string                 Değişkenler çözümlenmiş mesaj
 */
function resolveCampaignVariables(string $template, array $candidate, array $fallbacks): string
{
    $systemFallbacks = [
        'ad'         => 'Adayımız',
        'soyad'      => '',
        'mail'       => '',
        'email'      => '',
        'telefon'    => '',
        'phone'      => '',
        'universite' => 'Üniversiten',
        'bolum'      => 'Bölümün',
        'sinif'      => 'Profilin',
    ];

    $variables = [];
    if (isset($candidate['variables']) && is_array($candidate['variables'])) {
        foreach ($candidate['variables'] as $key => $value) {
            if (is_scalar($value)) {
                $variables[(string) $key] = trim((string) $value);
            }
        }
    }

    $candidateFieldByKey = [
        'ad'         => $candidate['firstName']  ?? '',
        'firstName'  => $candidate['firstName']  ?? '',
        'first_name' => $candidate['firstName']  ?? '',
        'isim'       => $candidate['firstName']  ?? '',
        'name'       => $candidate['firstName']  ?? '',
        'soyad'      => $candidate['lastName']   ?? '',
        'lastName'   => $candidate['lastName']   ?? '',
        'last_name'  => $candidate['lastName']   ?? '',
        'surname'    => $candidate['lastName']   ?? '',
        'mail'       => $candidate['email']      ?? '',
        'email'      => $candidate['email']      ?? '',
        'eposta'     => $candidate['email']      ?? '',
        'e_posta'    => $candidate['email']      ?? '',
        'telefon'    => $candidate['phone']      ?? '',
        'phone'      => $candidate['phone']      ?? '',
        'tel'        => $candidate['phone']      ?? '',
        'gsm'        => $candidate['phone']      ?? '',
        'cep'        => $candidate['phone']      ?? '',
        'mobile'     => $candidate['phone']      ?? '',
        'mobil'      => $candidate['phone']      ?? '',
        'universite' => $candidate['university'] ?? '',
        'university' => $candidate['university'] ?? '',
        'okul'       => $candidate['university'] ?? '',
        'school'     => $candidate['university'] ?? '',
        'bolum'      => $candidate['department'] ?? '',
        'bölüm'      => $candidate['department'] ?? '',
        'department' => $candidate['department'] ?? '',
        'sinif'      => $candidate['grade']      ?? '',
        'sınıf'      => $candidate['grade']      ?? '',
        'grade'      => $candidate['grade']      ?? '',
        'class'      => $candidate['grade']      ?? '',
    ];

    $resolved = preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/u', static function (array $match) use ($variables, $candidateFieldByKey, $fallbacks, $systemFallbacks): string {
        $rawKey = trim((string) ($match[1] ?? ''));
        if ($rawKey === '') {
            return (string) ($match[0] ?? '');
        }

        if (!empty($variables)) {
            return array_key_exists($rawKey, $variables)
                ? (string) $variables[$rawKey]
                : (string) ($match[0] ?? '');
        }

        $normalizedKey = strtolower(str_replace([' ', '-'], '_', $rawKey));
        $value = '';
        if (array_key_exists($rawKey, $candidateFieldByKey)) {
            $value = trim((string) $candidateFieldByKey[$rawKey]);
        } elseif (array_key_exists($normalizedKey, $candidateFieldByKey)) {
            $value = trim((string) $candidateFieldByKey[$normalizedKey]);
        }

        if ($value === '') {
            $fallbackKey = array_key_exists($rawKey, $fallbacks) ? $rawKey : $normalizedKey;
            $value = trim((string) ($fallbacks[$fallbackKey] ?? ''));
            if ($value === '') {
                $value = $systemFallbacks[$fallbackKey] ?? '';
            }
        }

        return $value !== '' ? $value : (string) ($match[0] ?? '');
    }, $template);

    return $resolved ?? $template;
}

/**
 * SMS ayarlarını (opt-out, B000) uygulayarak son mesajı oluşturur.
 *
 * @param string $body        Değişkenler çözümlenmiş mesaj gövdesi
 * @param array  $smsSettings ['optOutChecked' => bool, 'optOutText' => string, 'b000Checked' => bool]
 * @return string             Gönderilecek son SMS metni
 */
function buildFinalSmsMessage(string $body, array $smsSettings): string
{
    $optOutChecked = (bool) ($smsSettings['optOutChecked'] ?? false);
    $optOutText    = trim((string) ($smsSettings['optOutText']   ?? ''));

    if ($optOutChecked && $optOutText !== '') {
        $body .= "\n" . $optOutText;
    }

    return $body;
}

/**
 * Template içinde kampanya değişkeni olup olmadığını kontrol eder.
 */
function hasCampaignVariables(string $template): bool
{
    return (bool) preg_match('/\{\{(ad|soyad|universite|bolum|sinif)\}\}/', $template);
}
