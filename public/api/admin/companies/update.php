<?php
/**
 * Endpoint: POST|PUT /api/admin/companies/update?id={companyId}
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companies.update');

$input = getJsonInput();
$identifier = trim((string) ($_GET['id'] ?? $_GET['slug'] ?? ($input['id'] ?? $input['slug'] ?? '')));

if ($identifier === '') {
    Response::error('Şirket ID veya slug zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$existing = adminCompaniesFetchByIdentifier($db, $identifier);

if (!$existing) {
    Response::error('Şirket bulunamadı.', 404);
}

$companyId = (string) $existing['id'];

$payload = adminCompaniesValidatePayload($input, false);

// `university_id` companies tablosunun değil club_profiles uydu tablosunun kolonudur;
// dinamik companies UPDATE'ine girmemeli. Ayrıştırıp ayrı upsert ederiz.
$hasUniversityUpdate = array_key_exists('university_id', $payload);
$universityId = $payload['university_id'] ?? null;
unset($payload['university_id']);

if (empty($payload) && !$hasUniversityUpdate) {
    Response::error('Güncellenecek alan belirtilmedi.', 422);
}

if (isset($payload['name']) && $payload['name'] !== $existing['name']) {
    $payload['slug'] = SlugHelper::generateUnique($db, 'companies', $payload['name'], null, $companyId);
}

// Etkin tür: payload'da geliyorsa onu, yoksa mevcut kaydı baz al.
$effectiveType = $payload['type'] ?? ($existing['type'] ?? 'company');

$db->beginTransaction();
try {
    if (!empty($payload)) {
        $setParts = [];
        foreach ($payload as $column => $_value) {
            $setParts[] = "{$column} = :{$column}";
        }
        $setParts[] = 'updated_at = NOW()';

        $stmt = $db->prepare("
            UPDATE companies
            SET " . implode(', ', $setParts) . "
            WHERE id = :id
            LIMIT 1
        ");

        foreach ($payload as $column => $value) {
            adminCompaniesBindValue($stmt, ":{$column}", $value);
        }
        $stmt->bindValue(':id', $companyId);
        $stmt->execute();
    }

    // Kulübe özel alan: university_id uydu tabloya upsert edilir (yalnızca kulüpler için).
    if ($hasUniversityUpdate && $effectiveType === 'club') {
        $uniId = (int) ($universityId ?? 0);
        if ($uniId <= 0) {
            throw new \InvalidArgumentException('Kulüp için üniversite seçimi zorunludur.');
        }
        $chk = $db->prepare("SELECT 1 FROM ref_universities WHERE id = :id LIMIT 1");
        $chk->execute([':id' => $uniId]);
        if (!$chk->fetchColumn()) {
            throw new \InvalidArgumentException('Geçersiz üniversite seçimi.');
        }
        $upsert = $db->prepare("
            INSERT INTO club_profiles (company_id, university_id)
            VALUES (:company_id, :university_id)
            ON DUPLICATE KEY UPDATE university_id = VALUES(university_id)
        ");
        $upsert->bindValue(':company_id', $companyId);
        $upsert->bindValue(':university_id', $uniId, PDO::PARAM_INT);
        $upsert->execute();
    }

    $db->commit();
} catch (\InvalidArgumentException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    Response::error($e->getMessage(), 422);
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $e;
}

$company = adminCompaniesFetch($db, $companyId);
Response::success($company, 'Şirket güncellendi.');
