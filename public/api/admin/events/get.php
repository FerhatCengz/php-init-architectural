<?php
/**
 * ============================================================================
 * ADMIN ETKİNLİK DETAY API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/events/get?id={eventIdOrSlug}
 * Amaç     : Admin panelindeki tekil etkinliği detay sayfası için getirir.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - events.read permission'ı gerekir.
 *
 * Performans:
 *   - Liste endpoint'i description çekmez; ağır açıklama sadece bu detay
 *     endpoint'inde tek kayıt için alınır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('events.read');

$identifier = trim((string) ($_GET['id'] ?? $_GET['slug'] ?? ''));

if ($identifier === '') {
    Response::error('Etkinlik ID veya slug zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$hasModerationFeedbacks = adminEventTableExists($db, 'moderation_feedbacks');

$feedbackJoin = $hasModerationFeedbacks
    ? "
    LEFT JOIN moderation_feedbacks mf
      ON mf.entity_type = 'EVENT'
     AND mf.entity_id = e.id
     AND mf.feedback_type = 'REJECTION'"
    : '';

$rejectionReasonSelect = $hasModerationFeedbacks
    ? 'mf.reason AS rejectionReason'
    : 'NULL AS rejectionReason';

$stmt = $db->prepare("
    SELECT
        e.id,
        e.company_id AS companyId,
        e.title,
        e.slug,
        e.description,
        e.type,
        e.status,
        {$rejectionReasonSelect},
        e.start_date AS startDate,
        e.end_date AS endDate,
        e.location_type AS locationType,
        e.location,
        e.city,
        e.quota,
        e.image_url AS imageUrl,
        e.view_count AS viewCount,
        e.is_external_application AS isExternalApplication,
        e.external_application_url AS externalApplicationUrl,
        e.created_at AS createdAt,
        e.updated_at AS updatedAt,
        COALESCE(erc.registrationCount, 0) AS registrationCount,
        ROUND(
            CASE
                WHEN e.view_count > 0 THEN (COALESCE(erc.registrationCount, 0) / e.view_count) * 100
                ELSE 0
            END,
            2
        ) AS conversionRate,
        c.name AS companyName,
        c.slug AS companySlug,
        c.logo_url AS companyLogoUrl,
        c.cover_image_url AS companyCoverImageUrl,
        COALESCE(c.sector, '-') AS companySector
    FROM events e
    INNER JOIN companies c ON c.id = e.company_id
    LEFT JOIN (
        SELECT event_id, COUNT(*) AS registrationCount
        FROM event_registrations
        WHERE status <> 'IPTAL'
        GROUP BY event_id
    ) erc ON erc.event_id = e.id
    {$feedbackJoin}
    WHERE e.id = :id OR e.slug = :slug
    LIMIT 1
");
$stmt->bindValue(':id', $identifier);
$stmt->bindValue(':slug', $identifier);
$stmt->execute();

$event = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$event) {
    Response::error('Etkinlik bulunamadı.', 404);
}

$event['companySector'] = adminEventStandardizeSectorLabel((string) ($event['companySector'] ?? ''));
$event['quota'] = (int) ($event['quota'] ?? 0);
$event['viewCount'] = (int) ($event['viewCount'] ?? 0);
$event['registrationCount'] = (int) ($event['registrationCount'] ?? 0);
$event['conversionRate'] = (float) ($event['conversionRate'] ?? 0);
$event['isExternalApplication'] = ((int) ($event['isExternalApplication'] ?? 0)) === 1;

Response::success($event);
