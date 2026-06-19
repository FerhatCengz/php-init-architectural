<?php

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companyUsers.update');

$input = getJsonInput();
$companyIdentifier = trim((string) ($input['company'] ?? ''));
$userId = trim((string) ($input['id'] ?? ''));
$name = trim((string) ($input['name'] ?? ''));
$email = trim((string) ($input['email'] ?? ''));
$title = trim((string) ($input['title'] ?? ''));
$roles = adminCompanyUserValidateRoles($input['roles'] ?? []);

if ($companyIdentifier === '' || $userId === '') {
    Response::error('Şirket ve kullanıcı ID zorunludur.', 422);
}

if (mb_strlen($name, 'UTF-8') < 2) {
    Response::error('Ad soyad zorunludur.', 422);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Geçerli bir e-posta adresi giriniz.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$company = adminCompanyUserResolveCompany($db, $companyIdentifier);
$existing = adminCompanyUserFetch($db, (string) $company['id'], $userId);

if (!$existing) {
    Response::error('Şirket kullanıcısı bulunamadı.', 404);
}

if (adminCompanyUserEmailExists($db, $email, $userId)) {
    Response::error('Bu e-posta adresi başka bir şirket kullanıcısına ait.', 409);
}

adminCompanyUserEnsureOwnerIntegrity($db, (string) $company['id'], $existing['roles'], $roles);

$emailChanged = $email !== $existing['email'];
$stmt = $db->prepare("
    UPDATE company_users
    SET
        name = :name,
        email = :email,
        title = :title,
        role = :role,
        email_verified_at = CASE WHEN :emailChanged = 1 THEN NULL ELSE email_verified_at END,
        verification_token = CASE WHEN :emailChanged = 1 THEN :verificationToken ELSE verification_token END,
        updated_at = NOW()
    WHERE id = :id AND company_id = :companyId
    LIMIT 1
");
$stmt->bindValue(':name', $name);
$stmt->bindValue(':email', $email);
adminCompaniesBindValue($stmt, ':title', $title === '' ? null : $title);
$stmt->bindValue(':role', json_encode($roles, JSON_UNESCAPED_UNICODE));
$stmt->bindValue(':emailChanged', $emailChanged ? 1 : 0, PDO::PARAM_INT);
adminCompaniesBindValue($stmt, ':verificationToken', $emailChanged ? bin2hex(random_bytes(32)) : null);
$stmt->bindValue(':id', $userId);
$stmt->bindValue(':companyId', $company['id']);
$stmt->execute();

$user = adminCompanyUserFetch($db, (string) $company['id'], $userId);
Response::success($user, 'Şirket kullanıcısı güncellendi.');
