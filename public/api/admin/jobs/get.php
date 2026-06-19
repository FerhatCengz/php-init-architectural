<?php
/**
 * ============================================================================
 * ADMIN İŞ İLANI DETAY API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/jobs/get?id={jobIdOrSlug}
 * Amaç     : Admin panelindeki tekil iş ilanı detayını tüm alanlarıyla getirir.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - jobs.read permission'ı gerekir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('jobs.read');

$identifier = trim((string) ($_GET['id'] ?? $_GET['slug'] ?? ''));

if ($identifier === '') {
    Response::error('İlan ID veya slug zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$hasModerationFeedbacks = adminTableExists($db, 'moderation_feedbacks');

$feedbackJoin = $hasModerationFeedbacks
    ? "
    LEFT JOIN moderation_feedbacks mf
      ON mf.entity_type = 'JOB'
     AND mf.entity_id = j.id
     AND mf.feedback_type = 'REJECTION'"
    : '';

$rejectionReasonSelect = $hasModerationFeedbacks
    ? 'mf.reason AS rejectionReason'
    : 'NULL AS rejectionReason';

$stmt = $db->prepare("
    SELECT
        j.id,
        j.company_id AS companyId,
        j.title,
        j.slug,
        j.description,
        j.cover_image_url AS coverImageUrl,
        j.type,
        j.work_model AS workModel,
        j.category,
        j.locations,
        j.status,
        {$rejectionReasonSelect},
        j.is_featured AS isFeatured,
        j.publish_date AS publishDate,
        j.expiration_date AS expirationDate,
        j.created_at AS createdAt,
        j.updated_at AS updatedAt,
        j.view_count AS viewCount,
        j.application_count AS applicationCount,
        ROUND(
            CASE
                WHEN j.view_count > 0 THEN (j.application_count / j.view_count) * 100
                ELSE 0
            END,
            2
        ) AS conversionRate,
        j.is_external_application AS isExternalApplication,
        j.external_application_url AS externalApplicationUrl,
        c.name AS companyName,
        c.slug AS companySlug,
        c.logo_url AS companyLogoUrl,
        c.cover_image_url AS companyCoverImageUrl,
        COALESCE(c.sector, '-') AS companySector
    FROM jobs j
    INNER JOIN companies c ON c.id = j.company_id
    {$feedbackJoin}
    WHERE j.id = :id OR j.slug = :slug
    LIMIT 1
");
$stmt->bindValue(':id', $identifier);
$stmt->bindValue(':slug', $identifier);
$stmt->execute();

$job = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

$locations = json_decode((string) ($job['locations'] ?? '[]'), true);
$job['locations'] = is_array($locations) ? $locations : [];
$job['companySector'] = adminStandardizeSectorLabel((string) ($job['companySector'] ?? ''));
$job['isFeatured'] = ((int) ($job['isFeatured'] ?? 0)) === 1;
$job['isExternalApplication'] = ((int) ($job['isExternalApplication'] ?? 0)) === 1;

Response::success($job);
