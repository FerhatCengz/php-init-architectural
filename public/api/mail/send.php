<?php
// public/api/Mail/Send.php

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../helpers/Logger.php';
require_once __DIR__ . '/../../models/CandidateCommunication.php';

// Method Check
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit;
}

// Auth Check
try {
    $userData = AuthMiddleware::authenticate(); // Returns decoded payload or exits with 401
    $user_id = $userData['id'] ?? null; // Adjust based on JWT structure
    $decoded_data = $userData; // For compatibility
} catch (Exception $e) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized: ' . $e->getMessage()]);
    exit;
}

/**
 * GÜVENLİK KATMANI 0: Hesap Türü Yeteneği (default-deny)
 * Mimar Notu: Mail gönderimi aday/ilan sürecine aittir. Üniversite kulüpleri
 * (type='club') bu yeteneğe sahip DEĞİLDİR. Tür DB'den canlı çözülür; bayat token
 * bypass edemez. 403 ENTITY_TYPE_FORBIDDEN ile durur.
 */
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_SEND);

// Input Validation
$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    exit;
}

$to = $input['to'] ?? [];
$subject = $input['subject'] ?? '';
$content = $input['content'] ?? ''; // HTML Body
$attachments = $input['attachments'] ?? [];
$jobId = trim($input['job_id'] ?? ''); // UUID — zorunlu alan
$tag = trim($input['tag'] ?? ''); // Bildirim etiketi (Opsiyonel)

if (empty($to) || empty($subject) || empty($content)) {
    echo json_encode(['success' => false, 'error' => 'Missing required fields (to, subject, content)']);
    exit;
}

/**
 * GÜVENLİK KATMANI 1: Job ID Zorunluluğu
 * Mimar Notu: Mail gönderimi sadece bir iş ilanı bağlamında yapılabilir.
 * Postman ile doğrudan istek atan saldırganlar bu kontrole takılır.
 */
if (empty($jobId)) {
    Logger::warn("[GÜVENLİK] Mail gönderimi job_id olmadan denendi. User: {$user_id}");
    Response::error('Mail göndermek için bir iş ilanı (job_id) belirtilmelidir.', 400);
    exit;
}

/**
 * GÜVENLİK KATMANI 2: İlan Sahiplik Kontrolü
 * Bu ilan, oturum açmış kullanıcının şirketine ait mi?
 * Saldırgan başka şirketin ilanını verse bile buraya takılır.
 */
$companyId = $decoded_data['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
    exit;
}

$db = DbConnection::getInstance()->getConnection();

$jobCheck = $db->prepare("
    SELECT id, title, type, work_model, category, slug, locations
    FROM jobs
    WHERE id = :id AND company_id = :company_id
    LIMIT 1
");
$jobCheck->execute([':id' => $jobId, ':company_id' => $companyId]);

$jobRow = $jobCheck->fetch(PDO::FETCH_ASSOC);
if (!$jobRow) {
    Logger::warn("[GÜVENLİK] Yetkisiz mail gönderim denemesi. User: {$user_id}, Job: {$jobId}");
    Response::error('Bu iş ilanı üzerinde mail gönderme yetkiniz yok.', 403);
    exit;
}

/**
 * GÜVENLİK KATMANI 3: Alıcı Doğrulama (Adaptif Performans)
 * Her alıcı email'inin bu iş ilanına başvurmuş bir aday olup olmadığı kontrol edilir.
 *
 * Mimar Notu: 2 strateji — alıcı sayısına göre otomatik seçim:
 *   ≤ 50 alıcı  → Fast Path: Tek IN() sorgusu (~5ms, TEMPORARY TABLE overhead yok)
 *   > 50 alıcı  → Heavy Path: TEMPORARY TABLE + LEFT JOIN (MySQL parametre limitine takılmaz)
 */

// Alıcı email listesini çıkar
$recipientEmails = [];
foreach ($to as $recipient) {
    if (is_string($recipient) && !empty($recipient)) {
        $recipientEmails[] = $recipient;
    } elseif (is_array($recipient) && !empty($recipient['email'])) {
        $recipientEmails[] = $recipient['email'];
    }
}

if (empty($recipientEmails)) {
    Response::error('Geçerli alıcı bulunamadı.', 400);
    exit;
}

// Tekrarlayan email'leri temizle (frontend hatası veya manipülasyona karşı)
$recipientEmails = array_values(array_unique($recipientEmails));
$recipientCount = count($recipientEmails);

// ═══════════════════════════════════════════════════════════════════════════
// FAST PATH: ≤ 50 alıcı — Tek IN() sorgusu ile doğrulama (~5ms)
// Mimar Notu: TEMPORARY TABLE oluşturma + INSERT + LEFT JOIN + DROP = 4 gereksiz DDL/DML.
// 1 alıcı için bu overhead 200-400ms. IN() ile tekil sorgu ~5ms.
// ═══════════════════════════════════════════════════════════════════════════
if ($recipientCount <= 50) {
    // Parameterized IN() — SQL Injection güvenli
    $placeholders = implode(',', array_fill(0, $recipientCount, '?'));

    $fastCheckSQL = "
        SELECT email, candidate_id FROM (
            SELECT c.email, c.id as candidate_id
            FROM applications a
            JOIN candidates c ON a.candidate_id = c.id
            WHERE a.job_id = ?

            UNION

            SELECT ec.email, ec.id as candidate_id
            FROM applications a
            JOIN external_candidates ec ON a.external_candidate_id = ec.id
            WHERE a.job_id = ?
        ) AS applicant_emails
        WHERE email IN ({$placeholders})
    ";

    // Bind: [jobId, jobId, email1, email2, ...]
    $bindParams = array_merge([$jobId, $jobId], $recipientEmails);
    $fastStmt = $db->prepare($fastCheckSQL);
    $fastStmt->execute($bindParams);
    $verificationResult = $fastStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $verifiedEmails = array_column($verificationResult, 'email');
    $emailToCandidateIdMap = [];
    foreach ($verificationResult as $row) {
        $emailToCandidateIdMap[$row['email']] = $row['candidate_id'];
    }

    // Doğrulanmamış alıcıları bul
    $unauthorizedEmails = array_diff($recipientEmails, $verifiedEmails);

    if (!empty($unauthorizedEmails)) {
        $blockedCount = count($unauthorizedEmails);
        $sample = implode(', ', array_slice(array_values($unauthorizedEmails), 0, 5));
        Logger::warn("[GÜVENLİK] Yetkisiz alıcıya mail denemesi. User: {$user_id}, Job: {$jobId}, Örnek: {$sample}");
        Response::error("Bu iş ilanına başvurusu olmayan alıcılara mail gönderilemez. ({$blockedCount} yetkisiz alıcı tespit edildi)", 403);
        exit;
    }

} else {
    // ═══════════════════════════════════════════════════════════════════════
    // HEAVY PATH: > 50 alıcı — TEMPORARY TABLE + LEFT JOIN
    // Mimar Notu: MySQL IN() clause 65535 parametre limiti var. Chunk INSERT bunu aşar.
    // ═══════════════════════════════════════════════════════════════════════

    // Hızlı ön kontrol — toplam başvuran sayısı karşılaştırma
    $countSQL = "
        SELECT COUNT(DISTINCT email) as total FROM (
            SELECT c.email FROM applications a
            JOIN candidates c ON a.candidate_id = c.id WHERE a.job_id = :jid1
            UNION
            SELECT ec.email FROM applications a
            JOIN external_candidates ec ON a.external_candidate_id = ec.id WHERE a.job_id = :jid2
        ) AS all_emails
    ";
    $countStmt = $db->prepare($countSQL);
    $countStmt->execute([':jid1' => $jobId, ':jid2' => $jobId]);
    $totalApplicants = (int) $countStmt->fetchColumn();

    if ($recipientCount > $totalApplicants) {
        Logger::warn("[GÜVENLİK] Alıcı: {$recipientCount} > Başvuran: {$totalApplicants}. User: {$user_id}");
        Response::error("Alıcı sayısı bu ilandaki toplam başvuranı aşıyor.", 403);
        exit;
    }

    $db->exec("CREATE TEMPORARY TABLE _mail_verify_recipients (
        email VARCHAR(320) NOT NULL, INDEX idx_email (email)
    ) ENGINE=MEMORY DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    foreach (array_chunk($recipientEmails, 5000) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '(?)'));
        $db->prepare("INSERT INTO _mail_verify_recipients (email) VALUES {$ph}")->execute($chunk);
    }

    $unverifiedSQL = "
        SELECT tr.email FROM _mail_verify_recipients tr
        LEFT JOIN (
            SELECT c.email FROM applications a
            JOIN candidates c ON a.candidate_id = c.id WHERE a.job_id = :jid1
            UNION
            SELECT ec.email FROM applications a
            JOIN external_candidates ec ON a.external_candidate_id = ec.id WHERE a.job_id = :jid2
        ) v ON tr.email = v.email
        WHERE v.email IS NULL LIMIT 10
    ";
    $unvStmt = $db->prepare($unverifiedSQL);
    $unvStmt->execute([':jid1' => $jobId, ':jid2' => $jobId]);
    $unauthorizedEmails = $unvStmt->fetchAll(PDO::FETCH_COLUMN);

    // Mimar Notu: Get mappings for logging
    $verifiedIdsSQL = "
        SELECT tr.email, v.candidate_id FROM _mail_verify_recipients tr
        JOIN (
            SELECT c.email, c.id as candidate_id FROM applications a
            JOIN candidates c ON a.candidate_id = c.id WHERE a.job_id = :jid1
            UNION
            SELECT ec.email, ec.id as candidate_id FROM applications a
            JOIN external_candidates ec ON a.external_candidate_id = ec.id WHERE a.job_id = :jid2
        ) v ON tr.email = v.email
    ";
    $vIdStmt = $db->prepare($verifiedIdsSQL);
    $vIdStmt->execute([':jid1' => $jobId, ':jid2' => $jobId]);
    $mappingRows = $vIdStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $emailToCandidateIdMap = [];
    foreach ($mappingRows as $row) {
        $emailToCandidateIdMap[$row['email']] = $row['candidate_id'];
    }

    $db->exec("DROP TEMPORARY TABLE IF EXISTS _mail_verify_recipients");

    if (!empty($unauthorizedEmails)) {
        $sample = implode(', ', array_slice($unauthorizedEmails, 0, 5));
        Logger::warn("[GÜVENLİK] Yetkisiz alıcı. User: {$user_id}, Job: {$jobId}, Örnek: {$sample}");
        Response::error("Yetkisiz alıcılar tespit edildi. (" . count($unauthorizedEmails) . " adet)", 403);
        exit;
    }
}

$processedAttachments = [];
$tempFiles = [];

$prepareAttachments = static function () use (&$processedAttachments, &$tempFiles, $attachments): void {
    if (!empty($processedAttachments) || empty($attachments)) {
        return;
    }

    $allowedMimeTypes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'text/plain',
    ];

    foreach ($attachments as $att) {
        if (empty($att['content']) || empty($att['name'])) {
            continue;
        }

        $decodedContent = base64_decode($att['content']);
        if ($decodedContent === false) {
            Logger::error("[MAIL_ATTACHMENT_ERROR] Base64 decode başarısız: " . $att['name']);
            continue;
        }

        $tempFile = false;
        $tempDir = sys_get_temp_dir();
        if (is_dir($tempDir) && is_writable($tempDir)) {
            $tempFile = @tempnam($tempDir, 'mail_att_');
        }

        if (!$tempFile || !file_exists($tempFile)) {
            $projectTempDir = __DIR__ . '/../../temp';
            if (!is_dir($projectTempDir)) {
                $oldUmask = umask(0);
                mkdir($projectTempDir, 0750, true);
                umask($oldUmask);
            }
            $tempFile = $projectTempDir . '/mail_att_' . bin2hex(random_bytes(8)) . '.tmp';
        }

        if (@file_put_contents($tempFile, $decodedContent) === false) {
            Logger::error("[MAIL_ATTACHMENT_ERROR] Temp dosyaya yazılamadı: {$tempFile}");
            continue;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $realMime = finfo_file($finfo, $tempFile);
        finfo_close($finfo);

        if (!in_array($realMime, $allowedMimeTypes, true)) {
            Logger::warn("[MAIL_ATTACHMENT_REJECTED] Geçersiz MIME tipi: {$realMime} | Dosya: " . $att['name']);
            @unlink($tempFile);
            continue;
        }

        $tempFiles[] = $tempFile;
        $processedAttachments[] = [
            'path' => $tempFile,
            'name' => basename($att['name']),
            'mime' => $realMime,
        ];
    }
};

// Ekler queue kararından önce hazırlanır; queued gönderimde temp dosya kaybolmamalıdır.
$prepareAttachments();

// ═══════════════════════════════════════════════════════════════════════════
// KUYRUK YÖNLENDIRMESI: > QUEUE_THRESHOLD alıcı → company_mail_jobs kuyruğu
// Mimar Notu: Yüksek hacimli gönderimler (>50 alıcı) senkron değil arka planda
//             işlenir. AWS SES TPS limiti ve PHP timeout riski ortadan kalkar.
// ═══════════════════════════════════════════════════════════════════════════
require_once __DIR__ . '/../../cron-jobs/MailJob/MailJobConstants.php';

if ($recipientCount > MailJobConstants::QUEUE_THRESHOLD) {
    try {
        Logger::info("[MAIL_QUEUE_ENQUEUE_ATTEMPT] Alıcı: {$recipientCount} | Company: {$companyId} | User: {$user_id} | Job: {$jobId}");

        // Gönderen bilgilerini al
        $mailManager    = new MailManager();
        $queueFromEmail = $mailManager->getFromEmail();
        $queueFromName  = $decoded_data['context']['company_name'] ?? $mailManager->getFromName();
        $queueReplyTo   = $decoded_data['email'] ?? null;

        $db->beginTransaction();

        // 1. company_mail_jobs kaydı oluştur
        $insertJob = $db->prepare('
            INSERT INTO company_mail_jobs
                (company_id, user_id, job_id, subject, body, from_name, from_email, reply_to, tag,
                 status, total_count, queued_at)
            VALUES
                (:company_id, :user_id, :job_id, :subject, :body, :from_name, :from_email, :reply_to, :tag,
                 :status, :total, NOW())
        ');
        $insertJob->execute([
            ':company_id' => (string) $companyId,
            ':user_id'    => (string) $user_id,
            ':job_id'     => (string) $jobId,
            ':subject'    => $subject,
            ':body'       => $content,
            ':from_name'  => $queueFromName,
            ':from_email' => $queueFromEmail,
            ':reply_to'   => $queueReplyTo,
            ':tag'        => $tag ?: null,
            ':status'     => MailJobConstants::STATUS_QUEUED,
            ':total'      => $recipientCount,
        ]);
        $mailJobId = (int) $db->lastInsertId();

        // 2. company_mail_job_items — her alıcı için bir satır
        foreach (array_chunk($to, 500) as $chunk) {
            $valueParts = [];
            $params     = [];

            foreach ($chunk as $idx => $recipient) {
                $email  = is_array($recipient) ? ($recipient['email'] ?? '') : (string) $recipient;
                $vars   = is_array($recipient) ? ($recipient['variables'] ?? []) : [];
                $candId = $emailToCandidateIdMap[$email] ?? null;

                $ep = ":email_{$idx}";
                $vp = ":vars_{$idx}";
                $cp = ":cand_{$idx}";

                $valueParts[] = "(:job_id_{$idx}, {$ep}, {$vp}, {$cp})";
                $params[":job_id_{$idx}"] = $mailJobId;
                $params[$ep]              = $email;
                $params[$vp]              = !empty($vars) ? json_encode($vars, JSON_UNESCAPED_UNICODE) : null;
                $params[$cp]              = $candId !== null ? (string) $candId : null;
            }

            $db->prepare(
                'INSERT INTO company_mail_job_items (mail_job_id, email, variables, candidate_id) VALUES '
                . implode(',', $valueParts)
            )->execute($params);
        }

        $db->commit();

        // 3. Ek dosyaları kalıcı dizine taşı (temp dosyalar send sonrası silinecekti)
        if (!empty($processedAttachments)) {
            $attachDir = STORAGE_ROOT . '/mail-jobs/' . $mailJobId . '/attachments';
            if (!is_dir($attachDir)) {
                mkdir($attachDir, 0750, true);
            }
            foreach ($processedAttachments as $att) {
                $dest = $attachDir . '/' . basename($att['name']);
                @rename($att['path'], $dest);
                // rename başarısızsa kopyala
                if (!file_exists($dest)) {
                    @copy($att['path'], $dest);
                }
            }
            // Taşınan temp dosyaları finally bloğunun silmemesi için listeden çıkar
            $tempFiles = [];
        }

        // 4. Background worker spawn et
        $phpBinary  = PHP_BINARY ?: 'php';
        $scriptPath = realpath(__DIR__ . '/../../cron-jobs/company-mail-job-worker.php');
        if ($scriptPath && function_exists('exec')) {
            $disabled = array_map('trim', explode(',', ini_get('disable_functions')));
            if (!in_array('exec', $disabled, true)) {
                $cmd = sprintf('%s %s > /dev/null 2>&1 &', escapeshellarg($phpBinary), escapeshellarg($scriptPath));
                exec($cmd);
            }
        }

        Logger::info("[MAIL_QUEUE_ENQUEUED] Mail job #{$mailJobId} kuyruğa alındı. Alıcı: {$recipientCount}");

        http_response_code(202);
        echo json_encode([
            'success'     => true,
            'queued'      => true,
            'mail_job_id' => $mailJobId,
            'total'       => $recipientCount,
            'message'     => "{$recipientCount} alıcı kuyruğa alındı. Gönderim arka planda devam ediyor.",
        ]);
        exit;
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        foreach ($tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }

        Logger::error('[MAIL_QUEUE_ERROR] ' . $e->getMessage(), [
            'company_id' => (string) $companyId,
            'user_id' => (string) $user_id,
            'job_id' => (string) $jobId,
            'recipient_count' => $recipientCount,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        Response::error('Toplu mail kuyruğa alınırken hata oluştu. Lütfen tekrar deneyin.', 500);
        exit;
    }
}

// 1. Prepare Recipient Data (Frontend provides variables now)
$candidatesData = [];

// Normalize input based on what frontend sends
foreach ($to as $recipient) {
    if (is_string($recipient)) {
        // Legacy/Fallback: No variables available
        $candidatesData[$recipient] = [
            'email' => $recipient,
            'candidate.firstName' => '',
            'candidate.lastName' => '',
            'candidate.fullName' => '',
            'candidate.phone' => '',
            'candidate.email' => $recipient,
            'firstName' => '',
            'lastName' => '',
            'fullName' => '',
            'phone' => ''
        ];
    } elseif (is_array($recipient)) {
        // New structure: { email: '...', variables: {...} }
        $email = $recipient['email'] ?? '';
        if ($email) {
            $vars = $recipient['variables'] ?? [];
            $candidatesData[$email] = array_merge([
                'email' => $email,
                // Fallbacks if variables missing
                'candidate.firstName' => '',
                'candidate.lastName' => '',
                'candidate.fullName' => '',
                'candidate.phone' => ''
            ], $vars);
        }
    }
}

// Driver Seçimi — .env'deki MAIL_DRIVER otomatik okunur (argüman vermek gerekmez)
$mailManager = new MailManager();

// Gönderen bilgileri
// Mimar Notu: fromEmail ve fromName driver'a özgüdr— hardcode kaldırıldı.
// AWS mod: AWS_SES_FROM_EMAIL, Elastic mod: ELASTIC_MAIL_FROM_EMAIL
$companyName = $decoded_data['context']['company_name'] ?? $mailManager->getFromName();
$fromName = $companyName;
$fromEmail = $mailManager->getFromEmail();

// Job context (job.* değişkenlerinin kesin çözümlemesi için)
$jobLocations = [];
if (!empty($jobRow['locations'])) {
    $decodedLocations = json_decode($jobRow['locations'], true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decodedLocations)) {
        foreach ($decodedLocations as $loc) {
            if (is_string($loc) && trim($loc) !== '') {
                $jobLocations[] = trim($loc);
            }
        }
    } else {
        $splitLocations = array_map('trim', explode(',', (string) $jobRow['locations']));
        $jobLocations = array_values(array_filter($splitLocations, fn($loc) => $loc !== ''));
    }
}

$baseVariables = [
    'company.name' => (string) $companyName,
    'job.id' => (string) ($jobRow['id'] ?? ''),
    'job.title' => (string) ($jobRow['title'] ?? ''),
    'job.type' => (string) ($jobRow['type'] ?? ''),
    'job.work_model' => (string) ($jobRow['work_model'] ?? ''),
    'job.workModel' => (string) ($jobRow['work_model'] ?? ''),
    'job.category' => (string) ($jobRow['category'] ?? ''),
    'job.slug' => (string) ($jobRow['slug'] ?? ''),
    'job.location' => (string) ($jobLocations[0] ?? ''),
    'job.locations' => implode(', ', $jobLocations),
];

$results = [];
$successCount = 0;

function normalizeVariableKey(string $key): string
{
    return trim(str_replace(['{{', '}}'], '', $key));
}

// Helper for replacement ({{ token }} boşluk varyasyonlarını da destekler)
function replaceVariables(string $template, array $vars): string
{
    if ($template === '') {
        return '';
    }

    $normalizedVars = [];
    foreach ($vars as $key => $val) {
        $normalizedVars[normalizeVariableKey((string) $key)] = $val;
    }

    return preg_replace_callback('/{{\s*([A-Za-z0-9._-]+)\s*}}/', function ($matches) use ($normalizedVars) {
        $token = normalizeVariableKey((string) ($matches[1] ?? ''));
        if ($token === '' || !array_key_exists($token, $normalizedVars)) {
            return $matches[0]; // Çözümlenemeyen değişkeni olduğu gibi bırak (aşağıda yakalanacak)
        }

        $value = $normalizedVars[$token];
        return $value === null ? '' : (string) $value;
    }, $template);
}

function extractUnresolvedVariables(string $text): array
{
    if ($text === '') {
        return [];
    }

    preg_match_all('/{{\s*([A-Za-z0-9._-]+)\s*}}/', $text, $matches);
    if (empty($matches[1])) {
        return [];
    }

    $tokens = array_map(fn($token) => normalizeVariableKey((string) $token), $matches[1]);
    $tokens = array_values(array_filter($tokens, fn($token) => $token !== ''));
    return array_values(array_unique($tokens));
}

try {
    // ═══════════════════════════════════════════════════════════════════════════
    // CONCURRENT SEND — sendBatch() ile paralel gönderim
    // Mimar Notu: Eski foreach senkron loop her alıcı için ~2-3s bekliyordu.
    // sendBatch() tüm promise'leri önce dispatch eder, sonra toplu resolve eder.
    // 25 alıcı: Eski = 75s, Yeni = ~3-4s (AWS Guzzle connection pool)
    // ═══════════════════════════════════════════════════════════════════════════
    $batchItems = [];
    $unresolvedByEmail = [];

    foreach ($candidatesData as $email => $data) {
        $mergedVars = array_merge($baseVariables, $data);
        $resolvedSubject = replaceVariables((string) $subject, $mergedVars);
        $resolvedBody = replaceVariables((string) $content, $mergedVars);

        $unresolved = array_values(array_unique(array_merge(
            extractUnresolvedVariables($resolvedSubject),
            extractUnresolvedVariables($resolvedBody)
        )));

        if (!empty($unresolved)) {
            $unresolvedByEmail[$email] = $unresolved;
            continue;
        }

        $batchItems[] = [
            'email' => $email,
            'subject' => $resolvedSubject,
            'body' => $resolvedBody,
            'options' => [
                'attachments' => $processedAttachments,
                'fromName' => $fromName,
                'fromEmail' => $fromEmail,
                'replyTo' => $decoded_data['email'] ?? null
            ]
        ];
    }

    // Güvenlik: Çözümlenemeyen değişken varsa tek bir mail bile gönderme
    if (!empty($unresolvedByEmail)) {
        $tokenSet = [];
        foreach ($unresolvedByEmail as $tokens) {
            foreach ($tokens as $token) {
                $tokenSet[$token] = true;
            }
        }

        $tokenList = array_keys($tokenSet);
        sort($tokenList);
        $tokenPreview = implode(', ', array_slice($tokenList, 0, 10));

        Logger::error("[MAIL_TEMPLATE_ERROR] Çözümlenemeyen değişkenler: {$tokenPreview} | Job: {$jobId} | User: {$user_id}");
        Response::error("Mail gönderilmedi. Çözümlenemeyen değişken(ler): {$tokenPreview}. Lütfen şablonu düzeltin.", 422);
        exit;
    }

    $mailManager->setContext([
        'company_id' => (string) $companyId,
        'user_id'    => (string) $user_id,
    ]);
    $batchResults = $mailManager->sendBatch($batchItems);
    $commModel = new CandidateCommunication();

    foreach ($batchResults as $entry) {
        $r = $entry['result'];
        if (!empty($r['success'])) {
            $successCount++;
            $results[] = ['email' => $entry['email'], 'status' => 'sent', 'id' => $r['message_id'] ?? null];
            
            // Başarılı giden maili veritabanına logla
            if (!empty($tag) && isset($emailToCandidateIdMap[$entry['email']])) {
                $candId = $emailToCandidateIdMap[$entry['email']];
                try {
                    $commModel->logCommunication($companyId, $candId, $jobId, $tag, 'EMAIL', $user_id);
                } catch (\Exception $ex) {
                    Logger::error("[COMMUNICATION_LOG_ERROR] " . $ex->getMessage());
                }
            }
        } else {
            $results[] = ['email' => $entry['email'], 'status' => 'failed', 'error' => $r['error'] ?? 'Bilinmeyen hata'];
            Logger::error("[MAIL_SEND_ERROR] To: {$entry['email']} | Error: " . ($r['error'] ?? 'Bilinmeyen'));
        }
    }

} finally {
    // 3. Cleanup Temp Files
    foreach ($tempFiles as $file) {
        if (file_exists($file)) {
            unlink($file);
        }
    }
}

echo json_encode([
    'success' => $successCount > 0,
    'total' => count($to),
    'sent' => $successCount,
    'results' => $results
]);
