<?php
/**
 * ============================================================================
 * ADMIN ÖĞRENCİ / ADAY GEÇMİŞİ API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/students/history
 * Amaç     : Sheet açıldığında seçili öğrencinin son ilan/etkinlik geçmişini getirir.
 *
 * Performans:
 *   - Liste API'sinde çalışmaz; sadece detay sheet açılınca çağrılır.
 *   - Son 8 kayıtla sınırlıdır.
 *   - Platform adaylarında ilan + etkinlik, dış kaynak adaylarda ilan başvuruları döner.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('students.read');

$studentId = trim((string) ($_GET['id'] ?? ''));
$source = trim((string) ($_GET['source'] ?? 'platform'));
$limit = isset($_GET['limit']) ? max(1, min(8, (int) $_GET['limit'])) : 8;

if ($studentId === '') {
    Response::error('Öğrenci ID zorunludur.', 422);
}

if (!in_array($source, ['platform', 'external'], true)) {
    $source = 'platform';
}

$db = DbConnection::getInstance()->getConnection();

if ($source === 'external') {
    $stmt = $db->prepare("
        SELECT
            a.id,
            'job' AS type,
            j.id AS entityId,
            j.title,
            co.name AS companyName,
            co.slug AS companySlug,
            co.logo_url AS companyLogoUrl,
            CASE
                WHEN a.rejection_reason IS NOT NULL AND a.rejection_reason <> '' THEN 'rejected'
                WHEN p.type = 'FINAL_NEGATIVE' THEN 'rejected'
                WHEN p.type = 'FINAL_POSITIVE' THEN 'accepted'
                ELSE 'pending'
            END AS status,
            p.name AS stage,
            a.created_at AS occurredAt
        FROM applications a
        INNER JOIN jobs j ON j.id = a.job_id
        INNER JOIN companies co ON co.id = j.company_id
        LEFT JOIN pipelines p ON p.id = a.pipeline_id
        WHERE a.external_candidate_id = :studentId
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT :limit
    ");
    $stmt->bindValue(':studentId', $studentId);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    Response::success([
        'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'limit' => $limit,
    ]);
}

$stmt = $db->prepare("
    SELECT *
    FROM (
        SELECT
            a.id,
            'job' AS type,
            j.id AS entityId,
            j.title,
            co.name AS companyName,
            co.slug AS companySlug,
            co.logo_url AS companyLogoUrl,
            CASE
                WHEN a.rejection_reason IS NOT NULL AND a.rejection_reason <> '' THEN 'rejected'
                WHEN p.type = 'FINAL_NEGATIVE' THEN 'rejected'
                WHEN p.type = 'FINAL_POSITIVE' THEN 'accepted'
                ELSE 'pending'
            END AS status,
            p.name AS stage,
            a.created_at AS occurredAt
        FROM applications a
        INNER JOIN jobs j ON j.id = a.job_id
        INNER JOIN companies co ON co.id = j.company_id
        LEFT JOIN pipelines p ON p.id = a.pipeline_id
        WHERE a.candidate_id = :jobStudentId

        UNION ALL

        SELECT
            er.id,
            'event' AS type,
            e.id AS entityId,
            e.title,
            co.name AS companyName,
            co.slug AS companySlug,
            co.logo_url AS companyLogoUrl,
            CASE
                WHEN er.status = 'KATILDI' THEN 'attended'
                WHEN er.status = 'KATILMADI' THEN 'not_attended'
                WHEN er.status = 'IPTAL' THEN 'cancelled'
                ELSE 'registered'
            END AS status,
            e.type AS stage,
            er.registered_at AS occurredAt
        FROM event_registrations er
        INNER JOIN events e ON e.id = er.event_id
        INNER JOIN companies co ON co.id = e.company_id
        WHERE er.candidate_id = :eventStudentId
    ) history
    ORDER BY occurredAt DESC, id DESC
    LIMIT :limit
");
$stmt->bindValue(':jobStudentId', $studentId);
$stmt->bindValue(':eventStudentId', $studentId);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->execute();

Response::success([
    'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    'limit' => $limit,
]);
