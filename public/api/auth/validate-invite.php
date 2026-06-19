<?php

/**
 * Endpoint: GET /api/auth/validate-invite.php
 *
 * Admin ve şirket kullanıcılarının ortak davet ekranı için daveti doğrular.
 * Endpoint yalnızca HTTP/input sınırını ve bağımlılık kurulumunu yönetir;
 * hesap türüne özel veri erişimi ilgili handler sınıflarında kalır.
 */
require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$valid = Validator::validate($_GET, [
    'token' => 'required',
    'email' => 'required|email',
]);

$db = DbConnection::getInstance()->getConnection();
$invitationService = new InvitationService([
    new CompanyUserInvitationHandler($db),
    new AdminInvitationHandler($db),
]);

$invite = $invitationService->find($valid['token'], $valid['email']);
if ($invite === null) {
    Response::error('Davet bağlantısı geçersiz veya süresi dolmuş.', 404);
}

Response::success($invite);
