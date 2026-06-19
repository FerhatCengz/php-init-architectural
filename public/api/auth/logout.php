<?php
/**
 * LOGOUT API
 * Endpoint: /auth/logout
 * Method: POST
 * 
 * Amaç: Refresh tokenı iptal ederek oturumu sonlandırır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/JwtService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();
$refreshToken = $input['refresh_token'] ?? null;

if ($refreshToken) {
    $jwtService = JwtService::getInstance();
    $jwtService->revokeRefreshToken($refreshToken);
    Logger::info("[LOGOUT] Token revoked.");
}

Response::success([], 'Başarıyla çıkış yapıldı.');
