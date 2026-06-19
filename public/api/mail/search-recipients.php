<?php
/**
 * [MODÜL: ALICI ARAMA (Recipient Autocomplete)]
 * Amaç: Belirli bir iş ilanı (job_id) bağlamında aday e-posta adresi arar.
 * Mimar Notu:
 *   - Genel arama (Context-less search) güvenlik ve performans nedeniyle KALDIRILDI.
 *   - Sadece `job_id` ile gelen istekler işlenir.
 *   - Performans için gereksiz JOIN'ler optimize edildi.
 *
 * @method GET
 * @param  string  q       Arama terimi (min 2 karakter)
 * @param  int     job_id  (ZORUNLU) İlan ID filtresi
 * @param  int     limit   (Opsiyonel) Sonuç limiti (varsayılan: 15, max: 30)
 * @return array { success: true, data: [{ id, email, fullName, type }] }
 */

require_once __DIR__ . '/../common.php';

// 1. Auth kontrolü
$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_SEND);

// 2. Girdi Doğrulama (Defensive Coding)
$q = trim($_GET['q'] ?? '');
$jobId = trim($_GET['job_id'] ?? ''); // UUID olduğu için string olarak alıyoruz
$limit = min(max((int) ($_GET['limit'] ?? 15), 1), 30);

// Validasyon: Arama terimi
if (mb_strlen($q) < 2) {
    Response::success([]); // Boş liste dön, hata fırlatma (UI için daha iyi)
    exit;
}

// Validasyon: Job ID Zorunluluğu
/*
 * Mimar Notu: Kullanıcı "Mail search sadece aldığı iş ilanı için geçerli olacak" dediği için
 * job_id olmadan yapılan istekleri reddediyoruz. Bu, gereksiz full-table scan'leri önler.
 */
if (empty($jobId)) {
    Logger::warn("[UYARI] Alıcı arama isteğinde job_id eksik. IP: " . $_SERVER['REMOTE_ADDR']);
    Response::error('Arama yapmak için bir iş ilanı (job_id) belirtilmelidir.', 400);
    exit;
}

// 3. Şirket Bağlamı
$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
    exit;
}

// 4. Veritabanı Bağlantısı
$db = DbConnection::getInstance()->getConnection();

try {
    // 5. Güvenlik Kontrolü: İlan bu şirkete mi ait?
    // Bu kontrolü ana sorgunun içine gömmek yerine burada hızlıca yaparak fail-fast uyguluyoruz.
    $checkStmt = $db->prepare("SELECT id FROM jobs WHERE id = :id AND company_id = :company_id LIMIT 1");
    $checkStmt->execute([':id' => $jobId, ':company_id' => $companyId]);

    if (!$checkStmt->fetch()) {
        Logger::warn("[GÜVENLİK] Yetkisiz iş ilanı erişim denemesi. User: {$user['id']}, Job: {$jobId}");
        Response::error('Belirtilen iş ilanı üzerinde işlem yapma yetkiniz yok.', 403);
        exit;
    }

    // 7. Optimize Edilmiş Arama Sorgusu
    // Mimar Notu: "jobs" JOIN'i kaldırıldı — yukarıda yetki kontrolü yapıldı (fail-fast).
    // İsim ve email üzerinden prefix arama yapılıyor (UX gereksinimi).
    $searchPattern = '%' . $q . '%';

    $sql = "
        SELECT
            c.id, c.email, c.first_name, c.last_name, c.phone,
            CONCAT(c.first_name, ' ', c.last_name) AS fullName,
            'REGISTERED' AS type
        FROM applications a
        JOIN candidates c ON a.candidate_id = c.id
        WHERE a.job_id = :job_id
          AND (
            c.email LIKE :q1
            OR c.first_name LIKE :q2
            OR c.last_name LIKE :q3
            OR CONCAT(c.first_name, ' ', c.last_name) LIKE :q4
          )

        UNION ALL

        SELECT
            ec.id, ec.email, ec.first_name, ec.last_name, ec.phone,
            CONCAT(ec.first_name, ' ', ec.last_name) AS fullName,
            'EXTERNAL' AS type
        FROM applications a
        JOIN external_candidates ec ON a.external_candidate_id = ec.id
        WHERE a.job_id = :job_id2
          AND (
            ec.email LIKE :q5
            OR ec.first_name LIKE :q6
            OR ec.last_name LIKE :q7
            OR CONCAT(ec.first_name, ' ', ec.last_name) LIKE :q8
          )

        LIMIT :limit
    ";

    $stmt = $db->prepare($sql);

    $stmt->bindValue(':job_id', $jobId);
    $stmt->bindValue(':q1', $searchPattern);
    $stmt->bindValue(':q2', $searchPattern);
    $stmt->bindValue(':q3', $searchPattern);
    $stmt->bindValue(':q4', $searchPattern);

    $stmt->bindValue(':job_id2', $jobId);
    $stmt->bindValue(':q5', $searchPattern);
    $stmt->bindValue(':q6', $searchPattern);
    $stmt->bindValue(':q7', $searchPattern);
    $stmt->bindValue(':q8', $searchPattern);

    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Sonuç işleme ve formatlama
    $formattedResults = [];
    foreach ($results as $row) {
        $formattedResults[] = [
            'id' => $row['id'],
            'email' => $row['email'],
            'fullName' => $row['fullName'],
            'type' => $row['type'],
            // Frontend için hazır değişkenler
            'variables' => [
                'candidate.firstName' => $row['first_name'] ?? '',
                'candidate.lastName' => $row['last_name'] ?? '',
                'candidate.fullName' => $row['fullName'],
                'candidate.email' => $row['email'],
                'candidate.phone' => $row['phone'] ?? ''
            ]
        ];
    }

    Response::success($formattedResults);

} catch (\Exception $e) {
    Logger::error("[KRİTİK HATA] Mail alıcı arama servisi başarısız. JobID: $jobId. Hata: " . $e->getMessage());
    Response::error('Arama sırasında teknik bir hata oluştu.', 500);
}
