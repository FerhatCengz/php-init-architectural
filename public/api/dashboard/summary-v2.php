<?php
/**
 * [MODÜL: DASHBOARD SUMMARY v2]
 * Amaç: Rol bazlı birleştirici dashboard endpoint'i.
 *
 * Mühendislik Notu (SRP):
 *   Her istatistik bloğu ayrı bir fonksiyonda hesaplanır.
 *   JWT context.permissions dizisine göre yalnızca ilgili bölümler sorgulanır
 *   → gereksiz SQL atılmaz (Performans).
 *
 * Mimari Karar (OCP):
 *   Yeni bir metrik eklendiğinde sadece:
 *     1) Yeni fonksiyon yaz
 *     2) Permission kontrolü ekle
 *   Mevcut kodda değişiklik gerekmez.
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id'];
$permissions = $user['context']['permissions'] ?? [];
$db = DbConnection::getInstance()->getConnection();

// Yardımcı: Permission kontrolü
// Mühendislik Notu: in_array strict mode ile tip güvenliği sağlanır
$hasPerm = fn(string $p): bool => in_array($p, $permissions, true);

// Tam erişim: OWNER veya ADMIN (company.update veya team.manage izni olan)
$hasFullAccess = $hasPerm('company.update') || $hasPerm('team.manage');
$hasJobAccess = $hasPerm('job.manage');
$hasEventAccess = $hasPerm('event.manage');

$sections = [];

// ─── 1. GENEL ÖZET (Sadece OWNER / ADMIN) ─────────────────────────────────
if ($hasFullAccess) {
    $sections['overview'] = getOverviewStats($db, $companyId);
}

// ─── 2. İLAN METRİKLERİ (OWNER / ADMIN / JOB_MANAGER) ────────────────────
if ($hasJobAccess) {
    $sections['jobs'] = getJobStats($db, $companyId);
    $sections['pipeline'] = getPipelineStats($db, $companyId);
    $sections['trend'] = getApplicationTrend($db, $companyId, 30);
}

// ─── 3. ETKİNLİK METRİKLERİ (OWNER / ADMIN / EVENT_MANAGER) ──────────────
if ($hasEventAccess) {
    $sections['events'] = getEventStats($db, $companyId);
}

// ─── 4. SON AKTİVİTELER (Herkese açık) ────────────────────────────────────
$sections['recent_activity'] = getRecentActivity($db, $companyId, $hasJobAccess, $hasEventAccess);

Response::success($sections);

// ═══════════════════════════════════════════════════════════════════════════
// FONKSİYONLAR (SRP — Her biri tek sorumluluk taşır)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Genel istatistikler: aktif ilan, toplam başvuru, toplam etkinlik, toplam görüntülenme.
 * Mühendislik Notu: Tek sorguda 4 metrik çekilir (performans).
 */
function getOverviewStats(PDO $db, string $companyId): array
{
    // Aktif İlan Sayısı
    $stmt = $db->prepare("SELECT COUNT(*) FROM jobs WHERE company_id = :cid AND status = 'YAYINDA'");
    $stmt->execute([':cid' => $companyId]);
    $activeJobs = (int) $stmt->fetchColumn();

    // Toplam Başvuru
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM applications a
        JOIN jobs j ON a.job_id = j.id
        WHERE j.company_id = :cid
    ");
    $stmt->execute([':cid' => $companyId]);
    $totalApplications = (int) $stmt->fetchColumn();

    // Toplam Etkinlik (Yayında + Geçmiş)
    $stmt = $db->prepare("SELECT COUNT(*) FROM events WHERE company_id = :cid AND status IN ('YAYINDA','GECMIS')");
    $stmt->execute([':cid' => $companyId]);
    $totalEvents = (int) $stmt->fetchColumn();

    // Toplam Görüntülenme (İlanlar)
    $stmt = $db->prepare("SELECT COALESCE(SUM(view_count), 0) FROM jobs WHERE company_id = :cid");
    $stmt->execute([':cid' => $companyId]);
    $totalViews = (int) $stmt->fetchColumn();

    // Dönüşüm oranı: başvuru / görüntülenme
    $conversionRate = $totalViews > 0 ? round(($totalApplications / $totalViews) * 100, 1) : 0;

    // Bu haftaki başvuru (karşılaştırma için)
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM applications a
        JOIN jobs j ON a.job_id = j.id
        WHERE j.company_id = :cid AND a.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    ");
    $stmt->execute([':cid' => $companyId]);
    $weekApplications = (int) $stmt->fetchColumn();

    // Geçen haftaki başvuru (değişim % hesabı)
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM applications a
        JOIN jobs j ON a.job_id = j.id
        WHERE j.company_id = :cid
          AND a.created_at >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
          AND a.created_at <  DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    ");
    $stmt->execute([':cid' => $companyId]);
    $prevWeekApplications = (int) $stmt->fetchColumn();

    $weekChangePercent = $prevWeekApplications > 0
        ? round((($weekApplications - $prevWeekApplications) / $prevWeekApplications) * 100, 1)
        : ($weekApplications > 0 ? 100 : 0);

    return [
        'active_jobs' => $activeJobs,
        'total_applications' => $totalApplications,
        'total_events' => $totalEvents,
        'total_views' => $totalViews,
        'conversion_rate' => $conversionRate,
        'week_applications' => $weekApplications,
        'week_change_percent' => $weekChangePercent,
    ];
}

/**
 * İlan metrikleri: bugünkü yeni başvurular, en çok başvuru alan ilanlar.
 */
function getJobStats(PDO $db, string $companyId): array
{
    // Bugünkü yeni başvuru
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM applications a
        JOIN jobs j ON a.job_id = j.id
        WHERE j.company_id = :cid AND DATE(a.created_at) = CURDATE()
    ");
    $stmt->execute([':cid' => $companyId]);
    $newToday = (int) $stmt->fetchColumn();

    // Aktif ilan sayısı
    $stmt = $db->prepare("SELECT COUNT(*) FROM jobs WHERE company_id = :cid AND status = 'YAYINDA'");
    $stmt->execute([':cid' => $companyId]);
    $activeJobs = (int) $stmt->fetchColumn();

    // Top 5 ilan (en çok başvuru)
    $stmt = $db->prepare("
        SELECT id, title, slug, status, application_count, view_count
        FROM jobs
        WHERE company_id = :cid
        ORDER BY application_count DESC
        LIMIT 5
    ");
    $stmt->execute([':cid' => $companyId]);
    $topJobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Sayıları doğru tipe çevir
    foreach ($topJobs as &$j) {
        $j['application_count'] = (int) $j['application_count'];
        $j['view_count'] = (int) $j['view_count'];
    }

    return [
        'new_today' => $newToday,
        'active_jobs' => $activeJobs,
        'top_jobs' => $topJobs,
    ];
}

/**
 * Pipeline dağılımı — tüm aktif ilanlardaki aday dağılımı.
 * Mühendislik Notu: GROUP BY ile tek sorguda tüm aşamalar çekilir.
 */
function getPipelineStats(PDO $db, string $companyId): array
{
    $stmt = $db->prepare("
        SELECT p.name, p.color, p.type, COUNT(a.id) as count
        FROM pipelines p
        JOIN jobs j ON p.job_id = j.id
        LEFT JOIN applications a ON a.pipeline_id = p.id
        WHERE j.company_id = :cid AND j.status NOT IN ('ARSIV')
        GROUP BY p.name, p.color, p.type
        ORDER BY
            CASE p.type
                WHEN 'DEFAULT' THEN 1
                WHEN 'CUSTOM'  THEN 2
                WHEN 'FINAL_POSITIVE' THEN 3
                WHEN 'FINAL_NEGATIVE' THEN 4
            END
    ");
    $stmt->execute([':cid' => $companyId]);
    $stages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total = 0;
    foreach ($stages as &$s) {
        $s['count'] = (int) $s['count'];
        $total += $s['count'];
    }

    return [
        'stages' => $stages,
        'total' => $total,
    ];
}

/**
 * Başvuru trendi — son N gün.
 * Her gün için başvuru ve görüntülenme sayısı döner.
 */
function getApplicationTrend(PDO $db, string $companyId, int $days): array
{
    $stmt = $db->prepare("
        SELECT DATE(a.created_at) as date, COUNT(*) as applications
        FROM applications a
        JOIN jobs j ON a.job_id = j.id
        WHERE j.company_id = :cid AND a.created_at >= DATE_SUB(CURDATE(), INTERVAL :days DAY)
        GROUP BY DATE(a.created_at)
        ORDER BY date ASC
    ");
    $stmt->execute([':cid' => $companyId, ':days' => $days]);
    $raw = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Eksik günleri 0 ile doldur (sürekli grafik için)
    $trend = [];
    $lookup = [];
    foreach ($raw as $r) {
        $lookup[$r['date']] = (int) $r['applications'];
    }

    for ($i = $days - 1; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $trend[] = [
            'date' => $date,
            'applications' => $lookup[$date] ?? 0,
        ];
    }

    return $trend;
}

/**
 * Etkinlik metrikleri: aktif/yaklaşan etkinlikler, toplam katılımcı.
 */
function getEventStats(PDO $db, string $companyId): array
{
    // Aktif etkinlik sayısı
    $stmt = $db->prepare("SELECT COUNT(*) FROM events WHERE company_id = :cid AND status = 'YAYINDA'");
    $stmt->execute([':cid' => $companyId]);
    $activeCount = (int) $stmt->fetchColumn();

    // Toplam katılımcı (tüm etkinlikler)
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM event_registrations er
        JOIN events e ON er.event_id = e.id
        WHERE e.company_id = :cid
    ");
    $stmt->execute([':cid' => $companyId]);
    $totalRegistrations = (int) $stmt->fetchColumn();

    // Bu haftaki yeni kayıtlar
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM event_registrations er
        JOIN events e ON er.event_id = e.id
        WHERE e.company_id = :cid AND er.registered_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    ");
    $stmt->execute([':cid' => $companyId]);
    $weekRegistrations = (int) $stmt->fetchColumn();

    // Yaklaşan 5 etkinlik (gelecek tarih, YAYINDA)
    $stmt = $db->prepare("
        SELECT e.id, e.title, e.slug, e.type, e.start_date, e.image_url, e.quota,
               (SELECT COUNT(*) FROM event_registrations er WHERE er.event_id = e.id) as registration_count
        FROM events e
        WHERE e.company_id = :cid AND e.status IN ('YAYINDA','TASLAK','ONAY_BEKLIYOR') AND e.start_date >= NOW()
        ORDER BY e.start_date ASC
        LIMIT 5
    ");
    $stmt->execute([':cid' => $companyId]);
    $upcoming = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($upcoming as &$ev) {
        $ev['registration_count'] = (int) $ev['registration_count'];
        $ev['quota'] = (int) $ev['quota'];
    }
    unset($ev);

    // En çok kayıt alan 5 etkinlik (top_jobs analoğu). IPTAL kayıtlar sayılmaz.
    $stmt = $db->prepare("
        SELECT e.id, e.title, e.slug, e.type, e.status, e.quota,
               COUNT(er.id) AS registration_count
        FROM events e
        LEFT JOIN event_registrations er
               ON er.event_id = e.id AND er.status <> 'IPTAL'
        WHERE e.company_id = :cid
        GROUP BY e.id, e.title, e.slug, e.type, e.status, e.quota
        ORDER BY registration_count DESC, e.start_date DESC
        LIMIT 5
    ");
    $stmt->execute([':cid' => $companyId]);
    $topEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($topEvents as &$te) {
        $te['registration_count'] = (int) $te['registration_count'];
        $te['quota'] = (int) $te['quota'];
    }
    unset($te);

    return [
        'active_count' => $activeCount,
        'total_registrations' => $totalRegistrations,
        'week_registrations' => $weekRegistrations,
        'upcoming' => $upcoming,
        'top_events' => $topEvents,
        'registration_trend' => getRegistrationTrend($db, $companyId, 30),
    ];
}

/**
 * Kayıt trendi — son N gün (getApplicationTrend'in etkinlik analoğu).
 * Her gün için iptal edilmemiş kayıt sayısı döner. Eksik günler 0 ile doldurulur.
 */
function getRegistrationTrend(PDO $db, string $companyId, int $days): array
{
    $stmt = $db->prepare("
        SELECT DATE(er.registered_at) as date, COUNT(*) as registrations
        FROM event_registrations er
        JOIN events e ON er.event_id = e.id
        WHERE e.company_id = :cid
          AND er.status <> 'IPTAL'
          AND er.registered_at >= DATE_SUB(CURDATE(), INTERVAL :days DAY)
        GROUP BY DATE(er.registered_at)
        ORDER BY date ASC
    ");
    $stmt->execute([':cid' => $companyId, ':days' => $days]);
    $raw = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $lookup = [];
    foreach ($raw as $r) {
        $lookup[$r['date']] = (int) $r['registrations'];
    }

    $trend = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $trend[] = [
            'date' => $date,
            'registrations' => $lookup[$date] ?? 0,
        ];
    }

    return $trend;
}

/**
 * Son aktiviteler — başvuru, kayıt ve etkinlik oluşturma.
 * Mühendislik Notu: UNION ALL ile tek sorguda farklı kaynaklar birleştirilir.
 * Rol bazına göre ilgili kaynaklar dahil edilir.
 */
function getRecentActivity(PDO $db, string $companyId, bool $hasJobAccess, bool $hasEventAccess): array
{
    $unions = [];
    $params = [];

    // Mühendislik Notu (MariaDB Uyumu):
    // MariaDB'de UNION ALL parçaları içinde doğrudan ORDER BY + LIMIT kullanılamaz.
    // Her sub-query parantez içindeki bir SELECT ile sarmalanmalıdır.

    // Başvuru aktiviteleri
    if ($hasJobAccess) {
        $unions[] = "
            (SELECT 'application' as type,
                   CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,''), ' — ', j.title, ' ilanına başvurdu') as message,
                   a.created_at
            FROM applications a
            JOIN jobs j ON a.job_id = j.id
            LEFT JOIN candidates c ON a.candidate_id = c.id
            WHERE j.company_id = :cid_app
            ORDER BY a.created_at DESC
            LIMIT 5)
        ";
        $params[':cid_app'] = $companyId;
    }

    // Etkinlik kayıt aktiviteleri
    if ($hasEventAccess) {
        $unions[] = "
            (SELECT 'registration' as type,
                   CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,''), ' — ', e.title, ' etkinliğine kaydoldu') as message,
                   er.registered_at as created_at
            FROM event_registrations er
            JOIN events e ON er.event_id = e.id
            LEFT JOIN candidates c ON er.candidate_id = c.id
            WHERE e.company_id = :cid_reg
            ORDER BY er.registered_at DESC
            LIMIT 5)
        ";
        $params[':cid_reg'] = $companyId;
    }

    if (empty($unions)) {
        return [];
    }

    // Birleştir ve tarihe göre sırala
    $sql = "SELECT * FROM (" . implode(" UNION ALL ", $unions) . ") AS combined ORDER BY created_at DESC LIMIT 10";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
