<?php
require_once __DIR__ . '/../../common.php';

// Auth Check
$user = requireAuth();
$db = DbConnection::getInstance()->getConnection();

// Input Validation
$eventId = $_GET['event_id'] ?? null;
if (!$eventId) {
    Response::error('Event ID gerekli', 400);
}

// Check if user is authorized for this event (Company Check)
// Using a lightweight check without full object loading
$stmt = $db->prepare("SELECT company_id FROM events WHERE id = :id");
$stmt->execute([':id' => $eventId]);
$event = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$event) {
    Response::error('Etkinlik bulunamadı', 404);
}

if ($event['company_id'] !== $user['context']['company_id']) {
    Response::error('Yetkisiz erişim', 403);
}

// Date Calculations (PHP side is faster than SQL functions in WHERE clauses usually if indexed properly)
$todayStart = date('Y-m-d 00:00:00');
$yesterdayStart = date('Y-m-d 00:00:00', strtotime('yesterday'));
$yesterdayEnd = date('Y-m-d 23:59:59', strtotime('yesterday'));
$weekStart = date('Y-m-d 00:00:00', strtotime('monday this week'));
$monthStart = date('Y-m-d 00:00:00', strtotime('first day of this month'));

// Single Query for Summary Stats
// Optimized using SUM(CASE...) to hit the table once instead of 4 separate queries
$sql = "
SELECT
COUNT(*) as total,
SUM(CASE WHEN registered_at >= :today THEN 1 ELSE 0 END) as today,
SUM(CASE WHEN registered_at >= :yesterday_start AND registered_at <= :yesterday_end THEN 1 ELSE 0 END) as yesterday,
    SUM(CASE WHEN registered_at>= :week_start THEN 1 ELSE 0 END) as week,
    SUM(CASE WHEN registered_at >= :month_start THEN 1 ELSE 0 END) as month
    FROM event_registrations
    WHERE event_id = :event_id
    AND status != 'IPTAL'
    ";

// If status logic requires including 'KAYITLI', 'KATILDI', 'KATILMADI', etc.
// Usually 'IPTAL' is excluded from stats.

try {
    $stmt = $db->prepare($sql);
    $stmt->execute([
        ':event_id' => $eventId,
        ':today' => $todayStart,
        ':yesterday_start' => $yesterdayStart,
        ':yesterday_end' => $yesterdayEnd,
        ':week_start' => $weekStart,
        ':month_start' => $monthStart
    ]);

    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    // Ensure numbers (PDO might return strings)
    $response = [
        'total' => (int) $stats['total'],
        'today' => (int) $stats['today'],
        'yesterday' => (int) $stats['yesterday'],
        'week' => (int) $stats['week'],
        'month' => (int) $stats['month']
    ];

    Response::success($response);

} catch (Exception $e) {
    error_log($e->getMessage());
    Response::error('Sunucu hatası', 500);
}