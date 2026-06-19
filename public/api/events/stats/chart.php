<?php
require_once __DIR__ . '/../../common.php';

// Auth Check
$user = requireAuth();
$db = DbConnection::getInstance()->getConnection();

$eventId = $_GET['event_id'] ?? null;
$days = isset($_GET['days']) ? (int) $_GET['days'] : 7; // Default 7 days
$customStart = $_GET['start_date'] ?? null;
$customEnd = $_GET['end_date'] ?? null;

if (!$eventId) {
    Response::error('Event ID gerekli', 400);
}

// Company Check
$stmt = $db->prepare("SELECT company_id FROM events WHERE id = :id");
$stmt->execute([':id' => $eventId]);
$event = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$event || $event['company_id'] !== $user['context']['company_id']) {
    Response::error('Yetkisiz erişim', 403);
}

// Generate Date Range Series
$range = $_GET['range'] ?? null;

// Generate Date Range Series
if ($range === 'all') {
    // Dynamic Range: Min & Max Registration Date
    $rangeStmt = $db->prepare("SELECT DATE(MIN(registered_at)) as start_date, DATE(MAX(registered_at)) as end_date FROM event_registrations WHERE event_id = :id AND status != 'IPTAL'");
    $rangeStmt->execute([':id' => $eventId]);
    $bounds = $rangeStmt->fetch(PDO::FETCH_ASSOC);

    if ($bounds && $bounds['start_date']) {
        $startDate = $bounds['start_date'];
        $endDate = $bounds['end_date'] ?: date('Y-m-d');

        // If start and end are same, extend end by 1 day to show at least a dot/bar
        if ($startDate === $endDate) {
            // Optional: make it look like a range? No, user asked for exact range. 
            // But DatePeriod requires end > start if we want items.
            // Actually DatePeriod loop logic:
            // Period from start (inclusive) to end (exclusive in modify +1 day logic usually)
        }
    } else {
        // Fallback if no data
        $endDate = date('Y-m-d');
        $startDate = date('Y-m-d', strtotime("-7 days"));
    }
} elseif ($customStart && $customEnd) {
    $startDate = $customStart;
    $endDate = $customEnd;
} else {
    $endDate = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime("-$days days"));
}

// Optimized Query: Group by Date
$sql = "
SELECT
DATE(registered_at) as date,
COUNT(*) as count
FROM event_registrations
WHERE event_id = :event_id
AND registered_at >= :start_date AND registered_at <= :end_date
AND status != 'IPTAL'
GROUP BY DATE(registered_at)
ORDER BY date ASC
";

try {
    $stmt = $db->prepare($sql);
    $stmt->execute([
        ':event_id' => $eventId,
        ':start_date' => $startDate . ' 00:00:00',
        ':end_date' => $endDate . ' 23:59:59'
    ]);
    $results = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); // returns ['2024-01-01' => 12, ...]

    // Fill Gaps
    $chartData = [];
    $period = new DatePeriod(
        new DateTime($startDate),
        new DateInterval('P1D'),
        (new DateTime($endDate))->modify('+1 day')
    );

    $trDays = [
        'Mon' => 'Pzt',
        'Tue' => 'Sal',
        'Wed' => 'Çar',
        'Thu' => 'Per',
        'Fri' => 'Cum',
        'Sat' => 'Cmt',
        'Sun' =>
            'Paz'
    ];

    foreach ($period as $date) {
        $dateStr = $date->format('Y-m-d');
        $dayName = $trDays[$date->format('D')]; // TR short day name

        $count = isset($results[$dateStr]) ? (int) $results[$dateStr] : 0;

        // Debug
        // error_log("Date: $dateStr, Count: $count");

        $chartData[] = [
            'date' => $dateStr,
            'name' => $dayName, // For Recharts X-Axis
            'value' => $count
        ];
    }

    // Debug output
    error_log("Event ID: $eventId / Total Results: " . count($results));
    error_log(print_r($results, true));

    Response::success($chartData);

} catch (Exception $e) {
    error_log($e->getMessage());
    Response::error('Veri hatası', 500);
}