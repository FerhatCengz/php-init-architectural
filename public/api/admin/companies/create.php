<?php
/**
 * Endpoint: POST /api/admin/companies/create
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companies.create');

$input = getJsonInput();
$payload = adminCompaniesValidatePayload($input, true);

$db = DbConnection::getInstance()->getConnection();
$companyId = GuidHelper::generate();
$slug = SlugHelper::generateUnique($db, 'companies', $payload['name']);

// Hesap türü ve kulübe özel doğrulama. Kulüp ise üniversite (FK) zorunludur.
$type = $payload['type'] ?? 'company';
$universityId = $payload['university_id'] ?? null;
if ($type === 'club' && empty($universityId)) {
    Response::error('Kulüp oluşturmak için üniversite seçimi (university_id) zorunludur.', 422);
}
// Seçilen üniversite gerçekten var mı? (FK ihlalinden önce net hata)
if ($type === 'club' && $universityId) {
    $chk = $db->prepare("SELECT 1 FROM ref_universities WHERE id = :id LIMIT 1");
    $chk->execute([':id' => $universityId]);
    if (!$chk->fetchColumn()) {
        Response::error('Geçersiz üniversite seçimi.', 422);
    }
}

// Şirket ana kaydı + (kulüpse) uydu kaydı atomik olmalı.
$db->beginTransaction();
try {
    $stmt = $db->prepare("
        INSERT INTO companies (
            id,
            name,
            slug,
            logo_url,
            cover_image_url,
            website,
            sector,
            employee_count_range,
            about,
            address,
            address_iframe,
            socials,
            type,
            is_verified
        ) VALUES (
            :id,
            :name,
            :slug,
            :logo_url,
            :cover_image_url,
            :website,
            :sector,
            :employee_count_range,
            :about,
            :address,
            :address_iframe,
            :socials,
            :type,
            :is_verified
        )
    ");

    $stmt->bindValue(':id', $companyId);
    $stmt->bindValue(':name', $payload['name']);
    $stmt->bindValue(':slug', $slug);
    adminCompaniesBindValue($stmt, ':logo_url', $payload['logo_url'] ?? null);
    adminCompaniesBindValue($stmt, ':cover_image_url', $payload['cover_image_url'] ?? null);
    adminCompaniesBindValue($stmt, ':website', $payload['website'] ?? null);
    adminCompaniesBindValue($stmt, ':sector', $payload['sector'] ?? null);
    adminCompaniesBindValue($stmt, ':employee_count_range', $payload['employee_count_range'] ?? null);
    adminCompaniesBindValue($stmt, ':about', $payload['about'] ?? null);
    adminCompaniesBindValue($stmt, ':address', $payload['address'] ?? null);
    adminCompaniesBindValue($stmt, ':address_iframe', $payload['address_iframe'] ?? null);
    adminCompaniesBindValue($stmt, ':socials', $payload['socials'] ?? null);
    $stmt->bindValue(':type', $type);
    $stmt->bindValue(':is_verified', $payload['is_verified'] ?? 1, PDO::PARAM_INT);
    $stmt->execute();

    // Kulübe özel alanlar uydu tabloda (firma kayıtları burada satır tutmaz).
    if ($type === 'club') {
        $clubStmt = $db->prepare(
            "INSERT INTO club_profiles (company_id, university_id) VALUES (:company_id, :university_id)"
        );
        $clubStmt->bindValue(':company_id', $companyId);
        $clubStmt->bindValue(':university_id', (int) $universityId, PDO::PARAM_INT);
        $clubStmt->execute();
    }

    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $e;
}

$company = adminCompaniesFetch($db, $companyId);
Response::success($company, $type === 'club' ? 'Kulüp oluşturuldu.' : 'Şirket oluşturuldu.', 201);
