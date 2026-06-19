<?php
/**
 * ============================================================================
 * ADMIN ÇIKIŞ API
 * ============================================================================
 *
 * Endpoint : POST /api/admin/auth/logout
 * Amaç     : Refresh token'ı backend'de geçersiz kılar (revoke).
 *
 * HATA TOLERANSI:
 *   Frontend'de logout her zaman tamamlanır (adminTokenStorage temizlenir).
 *   Bu endpoint başarısız olsa bile kullanıcı logout yapılmış sayılır.
 *   Bu yüzden token yoksa veya geçersizse bile 200 dönüyoruz.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/JwtService.php';

// --------------------------------------------------------------------------
// GUARD: Sadece POST
// --------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// --------------------------------------------------------------------------
// REFRESH TOKEN'I İPTAL ET
// --------------------------------------------------------------------------
$input        = getJsonInput();
$refreshToken = $input['refresh_token'] ?? null;

if ($refreshToken) {
    try {
        JwtService::getInstance()->revokeRefreshToken($refreshToken);
        Logger::info('[ADMIN_LOGOUT] Refresh token revoke edildi.');
    } catch (\Exception $e) {
        // Token zaten geçersizse veya DB hatası → yine de başarı dön
        Logger::warn('[ADMIN_LOGOUT] Revoke başarısız (zararsız): ' . $e->getMessage());
    }
}

// --------------------------------------------------------------------------
// YANIT — Her durumda başarı (frontend buna göre davranıyor)
// --------------------------------------------------------------------------
Response::success([], 'Başarıyla çıkış yapıldı.');
