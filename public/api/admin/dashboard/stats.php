<?php
/**
 * ============================================================================
 * ADMIN DASHBOARD STATS API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/dashboard/stats
 * Amaç     : Admin dashboard için rol bazlı aggregate metrikleri döndürür.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - dashboard.read permission'ı gerekir.
 *   - Her dashboard bölümü ayrıca kendi modül permission'ına göre döner.
 */

require_once __DIR__ . '/../../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

function adminDashboardDateRange(array $params): array
{
    $start = trim((string) ($params['startDate'] ?? ''));
    $end = trim((string) ($params['endDate'] ?? ''));
    $isValidStart = preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) === 1;
    $isValidEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) === 1;

    if (!$isValidStart || !$isValidEnd || strtotime($start) === false || strtotime($end) === false || $start > $end) {
        $end = date('Y-m-d');
        $start = date('Y-m-d', strtotime('-29 days'));
    }

    $startTs = strtotime($start);
    $endTs = strtotime($end);
    $days = max(1, min(370, (int) floor(($endTs - $startTs) / 86400) + 1));

    if ($days > 370) {
        $end = date('Y-m-d', strtotime($start . ' +369 days'));
        $days = 370;
    }

    return [
        'startDate' => $start,
        'endDate' => $end,
        'startDateTime' => "{$start} 00:00:00",
        'endDateTime' => "{$end} 23:59:59",
        'days' => $days,
    ];
}

function adminDashboardTableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :table
    ");
    $stmt->execute([':table' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function adminDashboardColumnExists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :table
          AND COLUMN_NAME = :column
    ");
    $stmt->execute([':table' => $table, ':column' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function adminDashboardScalar(PDO $db, string $sql, array $bindings = []): int
{
    $stmt = $db->prepare($sql);
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    return (int) $stmt->fetchColumn();
}

function adminDashboardRows(PDO $db, string $sql, array $bindings = []): array
{
    $stmt = $db->prepare($sql);
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function adminDashboardDailySeries(string $startDate, int $days, array $raw, string $valueKey): array
{
    $lookup = [];
    foreach ($raw as $row) {
        $lookup[(string) $row['date']] = (int) ($row[$valueKey] ?? 0);
    }

    $series = [];
    for ($i = 0; $i < $days; $i++) {
        $date = date('Y-m-d', strtotime($startDate . " +{$i} days"));
        $series[] = [
            'date' => $date,
            $valueKey => $lookup[$date] ?? 0,
        ];
    }

    return $series;
}

function adminDashboardStatusDistribution(PDO $db, string $table, string $alias, array $range, ?string $dateColumn = 'created_at'): array
{
    $where = '1=1';
    $bindings = [];

    if ($dateColumn !== null && adminDashboardColumnExists($db, $table, $dateColumn)) {
        $where = "{$alias}.{$dateColumn} BETWEEN :startDate AND :endDate";
        $bindings[':startDate'] = $range['startDateTime'];
        $bindings[':endDate'] = $range['endDateTime'];
    }

    $rows = adminDashboardRows($db, "
        SELECT {$alias}.status AS status, COUNT(*) AS count
        FROM {$table} {$alias}
        WHERE {$where}
        GROUP BY {$alias}.status
        ORDER BY count DESC
    ", $bindings);

    return array_map(static fn(array $row): array => [
        'status' => (string) ($row['status'] ?? ''),
        'count' => (int) ($row['count'] ?? 0),
    ], $rows);
}

function adminDashboardCompanies(PDO $db, array $range): array
{
    $hasCreatedAt = adminDashboardColumnExists($db, 'companies', 'created_at');

    return [
        'total' => adminDashboardScalar($db, 'SELECT COUNT(*) FROM companies'),
        'active' => adminDashboardScalar($db, 'SELECT COUNT(*) FROM companies WHERE is_verified = 1'),
        'inactive' => adminDashboardScalar($db, 'SELECT COUNT(*) FROM companies WHERE is_verified = 0'),
        'newInRange' => $hasCreatedAt
            ? adminDashboardScalar($db, 'SELECT COUNT(*) FROM companies WHERE created_at BETWEEN :startDate AND :endDate', [
                ':startDate' => $range['startDateTime'],
                ':endDate' => $range['endDateTime'],
            ])
            : 0,
    ];
}

function adminDashboardJobs(PDO $db, array $range): array
{
    $hasApplicationCreatedAt = adminDashboardColumnExists($db, 'applications', 'created_at');
    $hasJobCreatedAt = adminDashboardColumnExists($db, 'jobs', 'created_at');
    $applicationTrend = [];
    $applicationsInRange = 0;

    if ($hasApplicationCreatedAt) {
        $applicationsInRange = adminDashboardScalar($db, "
            SELECT COUNT(*)
            FROM applications a
            INNER JOIN jobs j ON j.id = a.job_id
            WHERE a.created_at BETWEEN :startDate AND :endDate
        ", [
            ':startDate' => $range['startDateTime'],
            ':endDate' => $range['endDateTime'],
        ]);

        $rawTrend = adminDashboardRows($db, "
            SELECT DATE(a.created_at) AS date, COUNT(*) AS applications
            FROM applications a
            INNER JOIN jobs j ON j.id = a.job_id
            WHERE a.created_at BETWEEN :startDate AND :endDate
            GROUP BY DATE(a.created_at)
            ORDER BY date ASC
        ", [
            ':startDate' => $range['startDateTime'],
            ':endDate' => $range['endDateTime'],
        ]);
        $applicationTrend = adminDashboardDailySeries($range['startDate'], $range['days'], $rawTrend, 'applications');
    } else {
        $applicationTrend = adminDashboardDailySeries($range['startDate'], $range['days'], [], 'applications');
    }

    $topJobs = adminDashboardRows($db, "
        SELECT id, title, slug, status, application_count AS applicationCount, view_count AS viewCount
        FROM jobs
        ORDER BY application_count DESC, view_count DESC
        LIMIT 5
    ");

    return [
        'active' => adminDashboardScalar($db, "SELECT COUNT(*) FROM jobs WHERE status = 'YAYINDA'"),
        'pendingApproval' => adminDashboardScalar($db, "SELECT COUNT(*) FROM jobs WHERE status IN ('ONAY_BEKLIYOR', 'REDDEDILDI')"),
        'newInRange' => $hasJobCreatedAt
            ? adminDashboardScalar($db, 'SELECT COUNT(*) FROM jobs WHERE created_at BETWEEN :startDate AND :endDate', [
                ':startDate' => $range['startDateTime'],
                ':endDate' => $range['endDateTime'],
            ])
            : 0,
        'applicationsInRange' => $applicationsInRange,
        'totalViews' => adminDashboardScalar($db, 'SELECT COALESCE(SUM(view_count), 0) FROM jobs'),
        'statusDistribution' => adminDashboardStatusDistribution($db, 'jobs', 'j', $range, $hasJobCreatedAt ? 'created_at' : null),
        'applicationTrend' => $applicationTrend,
        'topJobs' => array_map(static fn(array $row): array => [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'slug' => (string) $row['slug'],
            'status' => (string) $row['status'],
            'applicationCount' => (int) $row['applicationCount'],
            'viewCount' => (int) $row['viewCount'],
        ], $topJobs),
    ];
}

function adminDashboardStudents(PDO $db, array $range): array
{
    $hasCreatedAt = adminDashboardColumnExists($db, 'candidates', 'created_at');

    $departmentRows = adminDashboardRows($db, "
        SELECT COALESCE(NULLIF(department, ''), 'Belirtilmemiş') AS label, COUNT(*) AS count
        FROM candidates
        GROUP BY COALESCE(NULLIF(department, ''), 'Belirtilmemiş')
        ORDER BY count DESC
        LIMIT 5
    ");

    return [
        'total' => adminDashboardScalar($db, 'SELECT COUNT(*) FROM candidates'),
        'newInRange' => $hasCreatedAt
            ? adminDashboardScalar($db, 'SELECT COUNT(*) FROM candidates WHERE created_at BETWEEN :startDate AND :endDate', [
                ':startDate' => $range['startDateTime'],
                ':endDate' => $range['endDateTime'],
            ])
            : 0,
        'topDepartments' => array_map(static fn(array $row): array => [
            'label' => (string) $row['label'],
            'count' => (int) $row['count'],
        ], $departmentRows),
    ];
}

function adminDashboardEvents(PDO $db, array $range): array
{
    $hasEventCreatedAt = adminDashboardColumnExists($db, 'events', 'created_at');
    $registrationTrend = [];

    $registrationsInRange = adminDashboardScalar($db, "
        SELECT COUNT(*)
        FROM event_registrations er
        INNER JOIN events e ON e.id = er.event_id
        WHERE er.status <> 'IPTAL'
          AND er.registered_at BETWEEN :startDate AND :endDate
    ", [
        ':startDate' => $range['startDateTime'],
        ':endDate' => $range['endDateTime'],
    ]);

    $rawTrend = adminDashboardRows($db, "
        SELECT DATE(er.registered_at) AS date, COUNT(*) AS registrations
        FROM event_registrations er
        INNER JOIN events e ON e.id = er.event_id
        WHERE er.status <> 'IPTAL'
          AND er.registered_at BETWEEN :startDate AND :endDate
        GROUP BY DATE(er.registered_at)
        ORDER BY date ASC
    ", [
        ':startDate' => $range['startDateTime'],
        ':endDate' => $range['endDateTime'],
    ]);
    $registrationTrend = adminDashboardDailySeries($range['startDate'], $range['days'], $rawTrend, 'registrations');

    $upcoming = adminDashboardRows($db, "
        SELECT e.id, e.title, e.slug, e.type, e.start_date AS startDate, e.quota,
               (
                   SELECT COUNT(*)
                   FROM event_registrations er
                   WHERE er.event_id = e.id AND er.status <> 'IPTAL'
               ) AS registrationCount
        FROM events e
        WHERE e.status = 'YAYINDA'
          AND e.start_date >= NOW()
        ORDER BY e.start_date ASC
        LIMIT 5
    ");

    $topEvents = adminDashboardRows($db, "
        SELECT e.id, e.title, e.slug, e.type, e.status, e.start_date AS startDate, e.quota, e.view_count AS viewCount,
               (
                   SELECT COUNT(*)
                   FROM event_registrations er
                   WHERE er.event_id = e.id AND er.status <> 'IPTAL'
               ) AS registrationCount
        FROM events e
        ORDER BY registrationCount DESC, e.view_count DESC
        LIMIT 5
    ");

    return [
        'active' => adminDashboardScalar($db, "SELECT COUNT(*) FROM events WHERE status = 'YAYINDA'"),
        'upcoming' => adminDashboardScalar($db, "SELECT COUNT(*) FROM events WHERE status = 'YAYINDA' AND start_date >= NOW()"),
        'pendingApproval' => adminDashboardScalar($db, "SELECT COUNT(*) FROM events WHERE status IN ('ONAY_BEKLIYOR', 'REDDEDILDI')"),
        'newInRange' => $hasEventCreatedAt
            ? adminDashboardScalar($db, 'SELECT COUNT(*) FROM events WHERE created_at BETWEEN :startDate AND :endDate', [
                ':startDate' => $range['startDateTime'],
                ':endDate' => $range['endDateTime'],
            ])
            : 0,
        'registrationsInRange' => $registrationsInRange,
        'statusDistribution' => adminDashboardStatusDistribution($db, 'events', 'e', $range, $hasEventCreatedAt ? 'created_at' : null),
        'registrationTrend' => $registrationTrend,
        'upcomingEvents' => array_map(static fn(array $row): array => [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'slug' => (string) $row['slug'],
            'type' => (string) $row['type'],
            'startDate' => $row['startDate'],
            'quota' => (int) $row['quota'],
            'registrationCount' => (int) $row['registrationCount'],
        ], $upcoming),
        'topEvents' => array_map(static fn(array $row): array => [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'slug' => (string) $row['slug'],
            'type' => (string) $row['type'],
            'status' => (string) $row['status'],
            'startDate' => $row['startDate'],
            'quota' => (int) $row['quota'],
            'registrationCount' => (int) $row['registrationCount'],
            'viewCount' => (int) $row['viewCount'],
        ], $topEvents),
    ];
}

function adminDashboardCampaigns(PDO $db, array $range): array
{
    if (!adminDashboardTableExists($db, 'campaigns')) {
        return [
            'active' => 0,
            'createdInRange' => 0,
            'totalRecipients' => 0,
            'totalSent' => 0,
            'totalFailed' => 0,
            'deliveryRate' => 0,
            'statusDistribution' => [],
        ];
    }

    $dateExpression = 'COALESCE(started_at, scheduled_at, created_at)';
    $createdInRange = adminDashboardScalar($db, "
        SELECT COUNT(*)
        FROM campaigns
        WHERE {$dateExpression} BETWEEN :startDate AND :endDate
    ", [
        ':startDate' => $range['startDateTime'],
        ':endDate' => $range['endDateTime'],
    ]);

    $totals = adminDashboardRows($db, "
        SELECT
            COALESCE(SUM(total_recipients), 0) AS totalRecipients,
            COALESCE(SUM(total_sent), 0) AS totalSent,
            COALESCE(SUM(total_failed), 0) AS totalFailed
        FROM campaigns
        WHERE {$dateExpression} BETWEEN :startDate AND :endDate
    ", [
        ':startDate' => $range['startDateTime'],
        ':endDate' => $range['endDateTime'],
    ])[0] ?? ['totalRecipients' => 0, 'totalSent' => 0, 'totalFailed' => 0];

    $totalRecipients = (int) $totals['totalRecipients'];
    $totalSent = (int) $totals['totalSent'];
    $totalFailed = (int) $totals['totalFailed'];

    $statusRows = adminDashboardRows($db, "
        SELECT status, COUNT(*) AS count
        FROM campaigns
        WHERE {$dateExpression} BETWEEN :startDate AND :endDate
        GROUP BY status
        ORDER BY count DESC
    ", [
        ':startDate' => $range['startDateTime'],
        ':endDate' => $range['endDateTime'],
    ]);

    return [
        'active' => adminDashboardScalar($db, "SELECT COUNT(*) FROM campaigns WHERE status IN ('queued', 'scheduled', 'sending')"),
        'createdInRange' => $createdInRange,
        'totalRecipients' => $totalRecipients,
        'totalSent' => $totalSent,
        'totalFailed' => $totalFailed,
        'deliveryRate' => $totalRecipients > 0 ? round(($totalSent / $totalRecipients) * 100, 1) : 0,
        'statusDistribution' => array_map(static fn(array $row): array => [
            'status' => (string) $row['status'],
            'count' => (int) $row['count'],
        ], $statusRows),
    ];
}

$admin = AuthMiddleware::authorize(['admin']);

if (!AuthMiddleware::adminHasPermission($admin, 'dashboard.read')) {
    Response::error('Bu işlem için yetkiniz yok. (Gerekli izin: dashboard.read)', 403);
}

$range = adminDashboardDateRange($_GET);
$db = DbConnection::getInstance()->getConnection();
$data = [
    'range' => [
        'startDate' => $range['startDate'],
        'endDate' => $range['endDate'],
        'days' => $range['days'],
    ],
    'availableSections' => [],
];

if (AuthMiddleware::adminHasPermission($admin, 'companies.read')) {
    $data['companies'] = adminDashboardCompanies($db, $range);
    $data['availableSections'][] = 'companies';
}

if (AuthMiddleware::adminHasPermission($admin, 'jobs.read')) {
    $data['jobs'] = adminDashboardJobs($db, $range);
    $data['availableSections'][] = 'jobs';
}

if (AuthMiddleware::adminHasPermission($admin, 'students.read')) {
    $data['students'] = adminDashboardStudents($db, $range);
    $data['availableSections'][] = 'students';
}

if (AuthMiddleware::adminHasPermission($admin, 'events.read')) {
    $data['events'] = adminDashboardEvents($db, $range);
    $data['availableSections'][] = 'events';
}

if (AuthMiddleware::adminHasPermission($admin, 'campaigns.read')) {
    $data['campaigns'] = adminDashboardCampaigns($db, $range);
    $data['availableSections'][] = 'campaigns';
}

$data['overview'] = [
    'totalCompanies' => (int) ($data['companies']['total'] ?? 0),
    'activeCompanies' => (int) ($data['companies']['active'] ?? 0),
    'activeJobs' => (int) ($data['jobs']['active'] ?? 0),
    'pendingJobs' => (int) ($data['jobs']['pendingApproval'] ?? 0),
    'totalStudents' => (int) ($data['students']['total'] ?? 0),
    'activeEvents' => (int) ($data['events']['active'] ?? 0),
    'upcomingEvents' => (int) ($data['events']['upcoming'] ?? 0),
    'activeCampaigns' => (int) ($data['campaigns']['active'] ?? 0),
];

Response::success($data);
