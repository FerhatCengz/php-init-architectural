<?php
/**
 * [API: TOPLU ADAY İÇE AKTARMA]
 * Endpoint: POST /api/candidates/bulk-import.php
 * 
 * Amaç: JSON formatında gelen aday listesini doğrular, temizler ve
 *        BulkCandidateService üzerinden toplu olarak veritabanına aktarır.
 * 
 * Güvenlik: AuthMiddleware (Scope: company, Roles: admin/company_admin/recruiter/user)
 * 
 * Mimar Notları:
 * - Satır bazlı validasyon: Geçersiz satırlar atlanır, geçerli olanlar işlenir.
 * - Payload limiti: Max 1000 aday satırı (DDoS/Memory Protection).
 * - İş kuralı kontrolü: job_id şirketin mi? pipeline_id o ilana ait mi?
 */

require_once __DIR__ . '/../common.php';

// ═══════════════════════════════════════════════════
// 1. AUTH & METHOD
// ═══════════════════════════════════════════════════
$user = AuthMiddleware::authorize(
    ['company'],
    ['admin', 'company_admin', 'recruiter', 'user', 'OWNER', 'ADMIN']
);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// ═══════════════════════════════════════════════════
// 2. INPUT & ÜST DÜZEY VALİDASYON
// ═══════════════════════════════════════════════════
$input = getJsonInput();

// Zorunlu alanların varlığı
$valid = Validator::validate($input, [
    'job_id' => 'required',
    'candidates' => 'required|array'
]);

$jobId = trim($valid['job_id']);
$pipelineId = isset($input['pipeline_id']) ? trim($input['pipeline_id']) : null;
$candidates = $valid['candidates'];
$sourceLabel = isset($input['source_label']) ? mb_substr(trim($input['source_label']), 0, 100) : 'Toplu İçe Aktarım';

// XSS Temizleme (source_label kullanıcıdan geliyor)
$sourceLabel = htmlspecialchars($sourceLabel, ENT_QUOTES, 'UTF-8');

// ═══════════════════════════════════════════════════
// 3. GUID FORMAT KONTROLÜ
// ═══════════════════════════════════════════════════
// Neden: Geçersiz UUID ile DB sorgularına gitmek kaynak israfı
$guidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!preg_match($guidPattern, $jobId)) {
    Response::error('Geçersiz job_id formatı. GUID bekleniyor.', 422);
}
if ($pipelineId && !preg_match($guidPattern, $pipelineId)) {
    Response::error('Geçersiz pipeline_id formatı. GUID bekleniyor.', 422);
}

// ═══════════════════════════════════════════════════
// 4. PAYLOAD LİMİTİ (Anti-Abuse)
// ═══════════════════════════════════════════════════
// Neden: 10.000+ satır gönderilirse memory/timeout patlar
$MAX_CANDIDATES = 1000;

if (empty($candidates)) {
    Response::error('En az bir aday verisi gönderilmelidir.', 422);
}

if (count($candidates) > $MAX_CANDIDATES) {
    Response::error(
        "Tek seferde en fazla {$MAX_CANDIDATES} aday gönderilebilir. Gönderilen: " . count($candidates),
        413
    );
}

// ═══════════════════════════════════════════════════
// 5. İŞ KURALI KONTROLÜ (Job & Pipeline Ownership)
// ═══════════════════════════════════════════════════
$db = DbConnection::getInstance()->getConnection();
$companyId = $user['context']['company_id'];
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);

// 5a. Job: Var mı ve bu şirkete ait mi?
$stmtJob = $db->prepare("SELECT id FROM jobs WHERE id = :jid AND company_id = :cid LIMIT 1");
$stmtJob->execute([':jid' => $jobId, ':cid' => $companyId]);

if (!$stmtJob->fetch()) {
    Response::error('İlan bulunamadı veya bu şirkete ait değil.', 404);
}

// 5b. Pipeline: Var mı ve bu ilana ait mi?
// 5b. Pipeline: Var mı ve bu ilana ait mi? (Eğer gönderildiyse)
if ($pipelineId) {
    $stmtPipe = $db->prepare("SELECT id FROM pipelines WHERE id = :pid AND job_id = :jid LIMIT 1");
    $stmtPipe->execute([':pid' => $pipelineId, ':jid' => $jobId]);

    if (!$stmtPipe->fetch()) {
        Response::error('Pipeline bulunamadı veya bu ilana ait değil.', 404);
    }
} else {
    // Gönderilmediyse: İlanın ilk pipeline aşamasını bul
    // Varsayım: pipelines tablosunda 'order' veya 'created_at' ile sıralama yapılabilir.
    // Garanti olsun diye rastgele bir tane alıyoruz (genelde 'Applied' ilk oluşturulandır).
    $stmtPipe = $db->prepare("SELECT id FROM pipelines WHERE job_id = :jid LIMIT 1");
    $stmtPipe->execute([':jid' => $jobId]);

    $defaultPipe = $stmtPipe->fetch(PDO::FETCH_ASSOC);
    if (!$defaultPipe) {
        Response::error('Bu ilan için tanımlı bir pipeline/aşama bulunamadı.', 404);
    }
    $pipelineId = $defaultPipe['id'];
}

// ═══════════════════════════════════════════════════
// 6. SATIR BAZLI VALİDASYON
// ═══════════════════════════════════════════════════
// Neden: Rakit Validator tüm veriyi tek seferde kesmek yerine,
// satır bazlı doğrulama yapıp geçersizleri topluyoruz.
// Böylece "100 satırdan 3'ü hatalı" detaylı raporlanır.

$validatedCandidates = [];
$validationErrors = [];
$allowedGenders = ['Kadın', 'Erkek', 'Belirtmek İstemiyorum'];

/**
 * İzin verilen sınıf değerleri — frontend worker ile senkron tutulmalıdır.
 * Neden: CSV'lerden gelen serbest metin "Yurt İçi" gibi yanlış değerlerin
 * veritabanına yazılmasını engeller.
 */
$allowedGrades = ['Hazırlık', '1. Sınıf', '2. Sınıf', '3. Sınıf', '4. Sınıf', '5. Sınıf', '6. Sınıf', 'Yeni Mezun', 'Mezun', 'Yüksek Lisans', 'Doktora'];

/**
 * Grade normalizasyonu — farklı formatları canonical formata çevirir.
 * "1" → "1. Sınıf", "hazirlik" → "Hazırlık", "Yurt İçi" → null (geçersiz)
 */
function normalizeGrade(string $raw, array $allowedGrades): ?string
{
    $val = mb_strtolower(trim($raw));
    if ($val === '')
        return null;

    // Direkt eşleşme
    foreach ($allowedGrades as $g) {
        if (mb_strtolower($g) === $val)
            return $g;
    }

    // Rakam tabanlı eşleşme
    $numericMap = [
        '1' => '1. Sınıf',
        '2' => '2. Sınıf',
        '3' => '3. Sınıf',
        '4' => '4. Sınıf',
        '5' => '5. Sınıf',
        '6' => '6. Sınıf',
    ];
    $cleanNum = preg_replace('/[^0-9]/', '', $val);
    if ($cleanNum !== '' && isset($numericMap[$cleanNum]))
        return $numericMap[$cleanNum];

    // Anahtar kelime tabanlı
    if (mb_strpos($val, 'hazırlık') !== false || mb_strpos($val, 'hazirlik') !== false || mb_strpos($val, 'prep') !== false)
        return 'Hazırlık';
    if (mb_strpos($val, 'yeni') !== false && mb_strpos($val, 'mezun') !== false)
        return 'Yeni Mezun';
    if ($val === 'mezun' || mb_strpos($val, 'graduate') !== false)
        return 'Mezun';
    if (mb_strpos($val, 'yüksek lisans') !== false || mb_strpos($val, 'master') !== false)
        return 'Yüksek Lisans';
    if (mb_strpos($val, 'doktora') !== false || mb_strpos($val, 'phd') !== false)
        return 'Doktora';

    return null;
}

foreach ($candidates as $index => $row) {
    $rowNum = $index + 1; // İnsan-okunur satır numarası
    $rowErrors = [];

    // --- Zorunlu Alanlar ---
    $firstName = isset($row['first_name']) ? trim($row['first_name']) : '';
    $lastName = isset($row['last_name']) ? trim($row['last_name']) : '';

    if (empty($firstName)) {
        $rowErrors[] = 'first_name zorunludur.';
    } elseif (mb_strlen($firstName) > 100) {
        $rowErrors[] = 'first_name en fazla 100 karakter olabilir.';
    }

    if (empty($lastName)) {
        $rowErrors[] = 'last_name zorunludur.';
    } elseif (mb_strlen($lastName) > 100) {
        $rowErrors[] = 'last_name en fazla 100 karakter olabilir.';
    }

    // --- Opsiyonel: Email ---
    $email = isset($row['email']) ? trim($row['email']) : null;
    if ($email !== null && $email !== '') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $rowErrors[] = 'Geçersiz e-posta formatı.';
            $email = null; // Geçersiz email'i silme, hata olarak kaydet
        } elseif (mb_strlen($email) > 255) {
            $rowErrors[] = 'email en fazla 255 karakter olabilir.';
            $email = null;
        } else {
            $email = strtolower($email);
        }
    } else {
        $email = null;
    }

    // --- Opsiyonel: Phone ---
    $phone = isset($row['phone']) ? trim($row['phone']) : null;
    if ($phone !== null && $phone !== '') {
        // Minimum 7 rakam, maksimum 15 rakam (uluslararası standart)
        $phoneDigits = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($phoneDigits) < 7 || strlen($phoneDigits) > 15) {
            $rowErrors[] = 'Geçersiz telefon numarası (7-15 rakam bekleniyor).';
            $phone = null;
        }
    } else {
        $phone = null;
    }

    // Email veya Phone zorunlu (en az biri - eşleşme için gerekli)
    if ($email === null && $phone === null && empty($rowErrors)) {
        $rowErrors[] = 'En az bir iletişim bilgisi gereklidir (email veya phone).';
    }

    // --- Opsiyonel: Diğer Alanlar (Max Length) ---
    $university = isset($row['university']) ? mb_substr(trim($row['university']), 0, 255) : null;
    $department = isset($row['department']) ? mb_substr(trim($row['department']), 0, 255) : null;

    // ─── Grade: Normalizasyon + Validasyon ───
    $gradeRaw = isset($row['grade']) ? trim($row['grade']) : '';
    $grade = null;
    if ($gradeRaw !== '') {
        $grade = normalizeGrade($gradeRaw, $allowedGrades);
        if ($grade === null) {
            $rowErrors[] = "Geçersiz sınıf değeri: '{$gradeRaw}'. Kabul edilenler: " . implode(', ', $allowedGrades);
        }
    }

    // Gender validasyonu (ENUM kontrolü)
    $gender = isset($row['gender']) ? trim($row['gender']) : 'Belirtmek İstemiyorum';
    if (!in_array($gender, $allowedGenders, true)) {
        $gender = 'Belirtmek İstemiyorum';
    }

    // --- Hata Varsa Bu Satırı Kaydet ve Atla ---
    if (!empty($rowErrors)) {
        $validationErrors[] = [
            'row' => $rowNum,
            'data' => ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email],
            'errors' => $rowErrors
        ];
        continue;
    }

    // --- Temizlenmiş Veriyi Listeye Ekle ---
    $validatedCandidates[] = [
        'first_name' => htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8'),
        'last_name' => htmlspecialchars($lastName, ENT_QUOTES, 'UTF-8'),
        'email' => $email,
        'phone' => $phone,
        'university' => $university ? htmlspecialchars($university, ENT_QUOTES, 'UTF-8') : null,
        'department' => $department ? htmlspecialchars($department, ENT_QUOTES, 'UTF-8') : null,
        'grade' => $grade, // Artık normalizeGrade sonucu, güvenli
        'gender' => $gender,
        'applied_date' => isset($row['applied_date']) ? $row['applied_date'] : null
    ];
}

// Tüm satırlar geçersizse işlemi durdur
if (empty($validatedCandidates)) {
    Response::error('Tüm satırlar validasyondan geçemedi.', 422, [
        'validation_errors' => $validationErrors,
        'total_sent' => count($candidates),
        'total_invalid' => count($validationErrors)
    ]);
}

// ═══════════════════════════════════════════════════
// 7. SERVİS ÇAĞRISI (İş Mantığı)
// ═══════════════════════════════════════════════════
$startTime = microtime(true);

try {
    $service = new BulkCandidateService();
    $stats = $service->importCandidates($companyId, $jobId, $pipelineId, $validatedCandidates, $sourceLabel);

    $elapsedMs = round((microtime(true) - $startTime) * 1000);

    // Validasyon hatalarını stats'a ekle
    $stats['validation_errors'] = $validationErrors;
    $stats['total_sent'] = count($candidates);
    $stats['total_valid'] = count($validatedCandidates);
    $stats['total_invalid'] = count($validationErrors);
    $stats['elapsed_ms'] = $elapsedMs;

    Logger::info("[BULK_IMPORT] İşlem tamamlandı. İlan: {$jobId}, Süre: {$elapsedMs}ms, Başarılı: {$stats['success']}, Atlanan: {$stats['skipped']}, Hatalı: {$stats['failed']}");

    Response::success($stats, 'İçe aktarım tamamlandı.', 200);

} catch (Exception $e) {
    Logger::error("[KRİTİK_HATA] Bulk Import API: " . $e->getMessage());
    Response::error('İşlem sırasında bir sunucu hatası oluştu.', 500);
}
