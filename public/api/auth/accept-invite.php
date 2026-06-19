<?php

/**
 * Endpoint: POST /api/auth/accept-invite.php
 *
 * Ortak davet kabul ekranından gelen parolayı ilgili hesap türüne uygular.
 * Endpoint hesap türünü veya tabloyu seçmez; bu karar InvitationService ve
 * enjekte edilen handler'lar tarafından verilir.
 */
require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$valid = Validator::validate(getJsonInput(), [
    'token' => 'required',
    'email' => 'required|email',
    'password' => 'required|min:8',
]);

$db = DbConnection::getInstance()->getConnection();
$invitationService = new InvitationService([
    new CompanyUserInvitationHandler($db),
    new AdminInvitationHandler($db),
]);

if (!$invitationService->accept($valid['token'], $valid['email'], $valid['password'])) {
    Response::error('Davet bağlantısı geçersiz veya süresi dolmuş.', 404);
}

Response::success([], 'Parolanız başarıyla oluşturuldu. Şimdi giriş yapabilirsiniz.');
