<?php
/**
 * [API: DAVET TOKEN KONTROL]
 * Amaç: Davet token'ının geçerliliğini kontrol eder ve şirket bilgisini döner.
 * Frontend bu bilgiyi "X Şirketine davet edildiniz" demek için kullanır.
 */
require_once __DIR__ . '/../../common.php';

$token = $_GET['token'] ?? null;

if (!$token) {
    Response::error('Token bulunamadı.', 400);
}

// Token doğrulama (SQL bilgisi model katmanında)
$companyUserModel = new CompanyUser();
$data = $companyUserModel->validateInviteToken($token);

if (!$data) {
    Response::error('Davet bağlantısı geçersiz veya süresi dolmuş.', 404);
}

// Güvenlik: Token geçerli, şirket ve kullanıcı özetini dön
Response::success([
    'email' => $data['email'],
    'user_name' => $data['user_name'],
    'company_name' => $data['company_name'],
    'company_logo' => $data['company_logo']
]);
