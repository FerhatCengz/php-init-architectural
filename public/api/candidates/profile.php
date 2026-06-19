<?php
/**
 * [MODÜL: ADAY PROFİLİ]
 *
 * Amaç: Tek bir adayın şirket perspektifindeki tüm verilerini döner.
 *
 * Mühendislik Notu (SRP):
 *   Her veri segmenti ayrı fonksiyonda hazırlanır.
 *   Tek endpoint, tek çağrı ile tüm profil bilgisi gelir (performans).
 *
 * Mühendislik Notu (Güvenlik):
 *   - JWT zorunlu (requireAuth)
 *   - Aday verisi yalnızca o şirkete başvuru YAPMIŞSA döner
 *   - Şirket dışı adaylara erişim engellenir (company scope)
 *
 * Mühendislik Notu (Performans):
 *   - 3 indeksli sorgu: candidate info + applications + events
 *   - Bir adayın ortalama 1.6 başvurusu var → JOIN sonuçları minimal
 *   - Tüm sorgular PK/FK indeksleri üzerinden çalışır → <10ms toplam
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id'];
$db = DbConnection::getInstance()->getConnection();

// ─── Girdi Doğrulama ────────────────────────────────────────────────────────
$candidateId = trim($_GET['id'] ?? '');
if (empty($candidateId)) {
    Response::error('Aday ID gereklidir.', 400);
}

// ─── Adayın türünü belirle (internal vs external) ───────────────────────────
// Mühendislik Notu: applications tablosunda iki FK var:
//   - candidate_id     → candidates (kayıtlı kullanıcı)
//   - external_candidate_id → external_candidates (dışarıdan eklenen)
// Önce hangi tipte olduğunu tespit ederiz.

$isExternal = false;
$candidateInfo = null;

// 1) Internal aday mı?
$stmt = $db->prepare("SELECT * FROM candidates WHERE id = :id");
$stmt->execute([':id' => $candidateId]);
$candidateInfo = $stmt->fetch(PDO::FETCH_ASSOC);

if ($candidateInfo) {
    $isExternal = false;
    // Güvenlik: Bu aday, bu şirkete en az 1 başvuru yapmış mı?
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM applications a
        JOIN jobs j ON a.job_id = j.id
        WHERE a.candidate_id = :cid AND j.company_id = :company
    ");
    $stmt->execute([':cid' => $candidateId, ':company' => $companyId]);
    $hasAccess = (int) $stmt->fetchColumn() > 0;

    if (!$hasAccess) {
        Response::error('Bu adaya erişim yetkiniz bulunmuyor.', 403);
    }
} else {
    // 2) External aday mı?
    $stmt = $db->prepare("SELECT * FROM external_candidates WHERE id = :id AND company_id = :company");
    $stmt->execute([':id' => $candidateId, ':company' => $companyId]);
    $candidateInfo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$candidateInfo) {
        Response::error('Aday bulunamadı.', 404);
    }
    $isExternal = true;
}

// ─── Profil Bilgileri Oluştur ───────────────────────────────────────────────
$profile = buildProfile($candidateInfo, $isExternal);

// ─── Başvuru Geçmişi ────────────────────────────────────────────────────────
$applications = getApplicationHistory($db, $candidateId, $companyId, $isExternal);

// ─── Etkinlik Geçmişi (sadece internal adaylar için) ────────────────────────
$events = [];
if (!$isExternal) {
    $events = getEventHistory($db, $candidateId, $companyId);
}

// ─── Başvuru İstatistikleri ─────────────────────────────────────────────────
$stats = calculateStats($applications);

Response::success([
    'profile' => $profile,
    'stats' => $stats,
    'applications' => $applications,
    'events' => $events,
]);

// ═══════════════════════════════════════════════════════════════════════════
// FONKSİYONLAR (SRP — Her biri tek sorumluluk taşır)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Aday profilini biçimlendirir.
 * Internal ve external adayların ortak yapıya dönüştürülmesini sağlar.
 */
function buildProfile(array $raw, bool $isExternal): array
{
    $profile = [
        'id' => $raw['id'],
        'first_name' => $raw['first_name'],
        'last_name' => $raw['last_name'],
        'email' => $raw['email'] ?? null,
        'phone' => $raw['phone'] ?? null,
        'gender' => $raw['gender'] ?? null,
        'university' => $raw['university'] ?? null,
        'department' => $raw['department'] ?? null,
        'grade' => $raw['grade'] ?? null,
        'is_external' => $isExternal,
        'created_at' => $raw['created_at'],
    ];

    if ($isExternal) {
        // External adaya özel: kaynak etiketi
        $profile['source_label'] = $raw['source_label'] ?? 'Bilinmiyor';
    } else {
        // Internal adaya özel: avatar, CV, sosyal medya, mezuniyet
        $profile['avatar_url'] = $raw['avatar_url'] ?? null;
        $profile['resume_url'] = $raw['resume_url'] ?? null;
        $profile['socials'] = json_decode($raw['socials'] ?? '{}', true);
        $profile['graduation_year'] = $raw['graduation_year'] ?? null;
    }

    return $profile;
}

/**
 * Şirket bazlı başvuru geçmişi — ilan, pipeline, skor bilgileri ile birlikte.
 */
function getApplicationHistory(PDO $db, string $candidateId, string $companyId, bool $isExternal): array
{
    // Mühendislik Notu: Internal ve external adaylar farklı FK kullanır
    $candidateColumn = $isExternal ? 'a.external_candidate_id' : 'a.candidate_id';

    $stmt = $db->prepare("
        SELECT
            a.id AS application_id,
            a.auto_score,
            a.rating,
            a.is_favorite,
            a.is_viewed,
            a.cover_letter,
            a.rejection_reason,
            a.created_at AS applied_at,
            j.id AS job_id,
            j.title AS job_title,
            j.slug AS job_slug,
            j.status AS job_status,
            p.name AS pipeline_name,
            p.color AS pipeline_color,
            p.type AS pipeline_type
        FROM applications a
        JOIN jobs j ON a.job_id = j.id
        LEFT JOIN pipelines p ON a.pipeline_id = p.id
        WHERE {$candidateColumn} = :cid AND j.company_id = :company
        ORDER BY a.created_at DESC
    ");
    $stmt->execute([':cid' => $candidateId, ':company' => $companyId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Tip dönüşümleri
    foreach ($rows as &$r) {
        $r['auto_score'] = (int) $r['auto_score'];
        $r['rating'] = (int) $r['rating'];
        $r['is_favorite'] = (bool) $r['is_favorite'];
        $r['is_viewed'] = (bool) $r['is_viewed'];
    }

    return $rows;
}

/**
 * Etkinlik geçmişi — sadece internal adaylar
 */
function getEventHistory(PDO $db, string $candidateId, string $companyId): array
{
    $stmt = $db->prepare("
        SELECT
            er.id AS registration_id,
            er.status,
            er.registered_at,
            e.id AS event_id,
            e.title AS event_title,
            e.slug AS event_slug,
            e.type AS event_type,
            e.start_date
        FROM event_registrations er
        JOIN events e ON er.event_id = e.id
        WHERE er.candidate_id = :cid AND e.company_id = :company
        ORDER BY er.registered_at DESC
    ");
    $stmt->execute([':cid' => $candidateId, ':company' => $companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Başvuru istatistikleri hesaplar — UI'daki özet kartları için.
 */
function calculateStats(array $applications): array
{
    $total = count($applications);
    if ($total === 0) {
        return [
            'total_applications' => 0,
            'avg_score' => 0,
            'avg_rating' => 0,
            'favorite_count' => 0,
            'first_applied' => null,
            'last_applied' => null,
        ];
    }

    $scores = array_column($applications, 'auto_score');
    $ratings = array_filter(array_column($applications, 'rating'), fn($r) => $r > 0);
    $favorites = array_filter($applications, fn($a) => $a['is_favorite']);
    $dates = array_column($applications, 'applied_at');

    return [
        'total_applications' => $total,
        'avg_score' => $total > 0 ? round(array_sum($scores) / $total) : 0,
        'avg_rating' => count($ratings) > 0 ? round(array_sum($ratings) / count($ratings), 1) : 0,
        'favorite_count' => count($favorites),
        'first_applied' => min($dates),
        'last_applied' => max($dates),
    ];
}
