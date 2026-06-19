<?php

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../../services/EmailTemplate.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companyUsers.create');

$input = getJsonInput();
$companyIdentifier = trim((string) ($input['company'] ?? ''));
$name = trim((string) ($input['name'] ?? ''));
$email = trim((string) ($input['email'] ?? ''));
$title = trim((string) ($input['title'] ?? ''));
$roles = adminCompanyUserValidateRoles($input['roles'] ?? []);

if ($companyIdentifier === '') {
    Response::error('Şirket zorunludur.', 422);
}

if (mb_strlen($name, 'UTF-8') < 2) {
    Response::error('Ad soyad zorunludur.', 422);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Geçerli bir e-posta adresi giriniz.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$company = adminCompanyUserResolveCompany($db, $companyIdentifier);

if (adminCompanyUserEmailExists($db, $email)) {
    Response::error('Bu e-posta adresi zaten bir şirket kullanıcısına ait.', 409);
}

$userId = GuidHelper::generate();
$token = bin2hex(random_bytes(32));
$tempPassword = bin2hex(random_bytes(16));

$stmt = $db->prepare("
    INSERT INTO company_users (
        id,
        company_id,
        name,
        email,
        title,
        role,
        password_hash,
        verification_token,
        email_verified_at
    ) VALUES (
        :id,
        :companyId,
        :name,
        :email,
        :title,
        :role,
        :passwordHash,
        :verificationToken,
        NULL
    )
");
$stmt->bindValue(':id', $userId);
$stmt->bindValue(':companyId', $company['id']);
$stmt->bindValue(':name', $name);
$stmt->bindValue(':email', $email);
adminCompaniesBindValue($stmt, ':title', $title === '' ? null : $title);
$stmt->bindValue(':role', json_encode($roles, JSON_UNESCAPED_UNICODE));
$stmt->bindValue(':passwordHash', password_hash($tempPassword, PASSWORD_BCRYPT));
$stmt->bindValue(':verificationToken', $token);
$stmt->execute();

try {
    $verifyLink = EnvLoader::get('FRONTEND_URL') . '/#/davet-kabul?token=' . $token . '&email=' . urlencode($email);
    $mailManager = new MailManager();
    $template = new EmailTemplate();

    try {
        $htmlBody = $template->render('team_invite', [
            'inviter_name' => 'YOUTHLEARN Admin',
            'company_name' => $company['name'] ?? '',
            'verify_link' => $verifyLink,
            'recipient_name' => $name,
        ]);
    } catch (Exception $templateError) {
        Logger::warn('[ADMIN_COMPANY_USER_INVITE] Template hatası: ' . $templateError->getMessage());
        $htmlBody = '<p>' . htmlspecialchars((string) ($company['name'] ?? '')) . ' ekibine davet edildiniz.</p>'
            . '<p><a href="' . htmlspecialchars($verifyLink) . '">Daveti Kabul Et</a></p>';
    }

    $mailManager->send($email, 'YOUTHLEARN Kariyer - Ekip Daveti', $htmlBody);
} catch (Exception $mailError) {
    Logger::error('[ADMIN_COMPANY_USER_INVITE] Davet e-postası gönderilemedi: ' . $mailError->getMessage());
}

$user = adminCompanyUserFetch($db, (string) $company['id'], $userId);
Response::success($user, 'Şirket kullanıcısı eklendi.', 201);
