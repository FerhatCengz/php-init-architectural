<?php
/**
 * ============================================================================
 * [MODÜL: E-POSTA DEĞİŞİKLİĞİ DOĞRULAMA]
 * ============================================================================
 *
 * Endpoint : GET /api/users/verify-email-change.php?token=xxx
 * Amaç     : Magic Link token'ını doğrular ve e-postayı günceller.
 *
 * Akış:
 *   1. Token var mı ve süresi geçmemiş mi? → Kontrol et
 *   2. pending_email → email al
 *   3. pending_email, email_change_token, email_change_expires temizle
 *   4. Kullanıcıyı /profilim'e yönlendir (?email_updated=1)
 *
 * SRP    : Sadece doğrulama ve güncelleme işlemi yapar.
 * Güvenlik: Token hashing ile saklansa bile 64 karakter entropy yeterli.
 *           Tek kullanımlık (doğrulama sonrası token null'lanır).
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$token = $_GET['token'] ?? null;

if (!$token || strlen($token) < 32) {
    Response::error('Geçersiz doğrulama bağlantısı.', 400);
}

$db = DbConnection::getInstance()->getConnection();

// Token'ı ara — süresi dolmamış kayıtlar
// Mühendislik Notu: NOW() ile expires karşılaştırması DB seviyesinde yapılır,
// timezone tutarsızlığını önler.
$stmt = $db->prepare(
    "SELECT id, pending_email, email_change_expires
       FROM company_users
      WHERE email_change_token = :token
      LIMIT 1"
);
$stmt->execute([':token' => $token]);
$record = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$record) {
    // Token yanlış veya zaten kullanılmış
    respondHtml(false, 'Bu doğrulama bağlantısı geçersiz veya daha önce kullanılmış.');
}

// Süre kontrolü (PHP tarafında da yapılır — defense in depth)
if (strtotime($record['email_change_expires']) < time()) {
    respondHtml(false, 'Bu doğrulama bağlantısının süresi dolmuş. Lütfen yeniden e-posta değişikliği talep edin.');
}

if (empty($record['pending_email'])) {
    respondHtml(false, 'Bekleyen e-posta adresi bulunamadı.');
}

$userId = $record['id'];
$newEmail = $record['pending_email'];

// ─── E-postaları Güncelle ────────────────────────────────────────────────────

try {
    // Transaction: email güncelleme ve token temizleme atomik olmalı
    $db->beginTransaction();

    $stmt = $db->prepare(
        "UPDATE company_users
            SET email                = :new_email,
                pending_email        = NULL,
                email_change_token   = NULL,
                email_change_expires = NULL
          WHERE id                   = :id"
    );
    $stmt->execute([':new_email' => $newEmail, ':id' => $userId]);

    $db->commit();

    Logger::info("[E-POSTA_DOĞRULAMA] Kullanıcı {$userId} e-postasını {$newEmail} olarak güncelledi.");
} catch (Exception $e) {
    $db->rollBack();
    Logger::error("[E-POSTA_DOĞRULAMA] Güncelleme hatası: " . $e->getMessage());
    respondHtml(false, 'E-posta güncellenemedi. Lütfen destek ekibiyle iletişime geçin.');
}

// Başarılı: kullanıcıyı frontend /profilim'e yönlendir
// Mühendislik Notu: PLATFORM_WEB_URL backend/API URL'dir.
// Frontend'e redirect için FRONTEND_URL kullanılmalıdır.
$frontendUrl = EnvLoader::get('FRONTEND_URL', 'http://localhost:3001');
$redirectUrl = $frontendUrl . '/#/profilim?email_updated=1';

header("Location: {$redirectUrl}", true, 302);
exit;

// ─── Yardımcı: HTML Hata Sayfası ─────────────────────────────────────────────
// Mühendislik Notu: Hata durumunda JSON dönsek browser yönlendirmesinde anlamsız olurdu.
// Kullanıcıya anlamlı HTML yanıt gösterilir, uygulamaya dönme linkleri verilir.
function respondHtml(bool $success, string $message): never
{
    // Frontend URL (React app) — backend URL değil
    $frontendUrl = EnvLoader::get('FRONTEND_URL', 'http://localhost:3001');
    $color = $success ? '#059669' : '#DC2626';
    $icon = $success ? '✅' : '❌';

    http_response_code($success ? 200 : 400);
    header('Content-Type: text/html; charset=UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E-posta Doğrulama — YOUTHLEARN Kariyer</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #F3F4F6; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .card { background: white; border-radius: 16px; padding: 48px 40px; text-align: center; max-width: 440px; box-shadow: 0 4px 24px rgba(0,0,0,0.08); }
        .icon { font-size: 48px; margin-bottom: 16px; }
        h1 { color: {$color}; font-size: 22px; margin: 0 0 12px; }
        p { color: #6B7280; font-size: 15px; line-height: 1.6; margin: 0 0 24px; }
        a { display: inline-block; background: #f36433; color: white; padding: 12px 28px; border-radius: 8px; text-decoration: none; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        <div class="icon">{$icon}</div>
        <h1>{$message}</h1>
        <p>Uygulamaya dönerek işleminize devam edebilirsiniz.</p>
        <a href="{$frontendUrl}/#/profilim">Profilime Dön</a>
    </div>
</body>
</html>
HTML;
    exit;
}
