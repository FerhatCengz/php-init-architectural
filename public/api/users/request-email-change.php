<?php
/**
 * ============================================================================
 * [MODÜL: E-POSTA DEĞİŞİKLİĞİ TALEBİ]
 * ============================================================================
 *
 * Endpoint : POST /api/users/request-email-change.php
 * Amaç     : Kullanıcının yeni e-posta adresi için doğrulama bağlantısı oluşturur.
 *
 * Akış:
 *   1. Yeni e-posta doğrula (format, benzersizlik, mevcut ile fark)
 *   2. Kriptografik token üret → DB'ye pending_email + token + expiry yaz
 *   3. YENİ e-postaya Magic Link maili gönder
 *   4. Eski e-posta geçerliliğini korur (henüz güncellenmez)
 *
 * SRP      : Sadece e-posta değişikliği talebi. Doğrulama → verify-email-change.php
 * Bug Fix  : entity_readById cache bypass için direkt PDO sorgusu kullanıldı.
 *            Cache stale data sorunu önlendi.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../services/EmailTemplate.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// JWT doğrulama
$authUser = AuthMiddleware::authenticate();
$userId = $authUser['id'];
$scope = $authUser['scope'];

// Yalnızca company scope destekleniyor
if ($scope !== 'company') {
    Response::error('Bu işlem yalnızca şirket kullanıcıları için geçerlidir.', 403);
}

$input = getJsonInput();
$newEmail = strtolower(trim($input['email'] ?? ''));

// ─── Girdi Doğrulama ──────────────────────────────────────────────────────────

if (empty($newEmail)) {
    Response::error('Yeni e-posta adresi belirtilmedi.', 400);
}

if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
    Response::error('Geçersiz e-posta formatı.', 422);
}

$db = DbConnection::getInstance()->getConnection();

// Mühendislik Notu: entity_readById 1 saatlik cache kullanır; cache'teki stale
// data ile karşılaştırma yapılmasın diye DOĞRUDAN DB sorgusu kullanılır.
$stmt = $db->prepare(
    "SELECT id, email, name, pending_email FROM company_users WHERE id = :id LIMIT 1"
);
$stmt->execute([':id' => $userId]);
$currentUser = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$currentUser) {
    Response::error('Kullanıcı bulunamadı.', 404);
}

// Mevcut ONAYLANMIŞ e-posta ile karşılaştır (pending_email değil!)
if (strtolower($currentUser['email']) === $newEmail) {
    Response::error('Yeni e-posta mevcut e-posta adresinizle aynı.', 409);
}

// Başka bir kullanıcı bu e-postayı kullanıyor mu?
$stmt = $db->prepare(
    "SELECT id FROM company_users WHERE email = :email AND id != :id LIMIT 1"
);
$stmt->execute([':email' => $newEmail, ':id' => $userId]);

if ($stmt->fetch()) {
    Response::error('Bu e-posta adresi başka bir hesaba ait.', 409);
}

// ─── Token Üretimi ────────────────────────────────────────────────────────────

// Mühendislik Notu: bin2hex(random_bytes(32)) = 64 karakter, kriptografik güvenli.
// md5/uniqid GÜVENLİ DEĞİL — race condition ve öngörülebilirlik açıkları.
$token = bin2hex(random_bytes(32));
$expires = date('Y-m-d H:i:s', strtotime('+24 hours'));

// DIREKT PDO: entity_update cache invalidate eder ama sonraki readById hâlâ
// cache'te kalabilir. En güvenli çözüm → raw UPDATE kullan.
$stmt = $db->prepare(
    "UPDATE company_users
        SET pending_email        = :pending_email,
            email_change_token   = :token,
            email_change_expires = :expires
      WHERE id                   = :id"
);
$updated = $stmt->execute([
    ':pending_email' => $newEmail,
    ':token' => $token,
    ':expires' => $expires,
    ':id' => $userId,
]);

if (!$updated || $stmt->rowCount() === 0) {
    Response::error('Talep kaydedilemedi. Lütfen tekrar deneyin.', 500);
}

// ─── E-posta Gönderimi ────────────────────────────────────────────────────────

$platformUrl = EnvLoader::get('PLATFORM_WEB_URL', 'http://localhost/YOUTHLEARN_ats/public');
$verifyLink = rtrim($platformUrl, '/') . '/users/verify-email-change?token=' . urlencode($token);

try {
    $mailer = new MailManager();
    $template = new EmailTemplate();

    $html = $template->render('email_change', [
        'name' => $currentUser['name'],
        'new_email' => $newEmail,
        'verify_link' => $verifyLink,
        'expiry_hours' => 24,
        'preheader' => 'E-posta adresinizi güncellemek için bağlantıya tıklayın.',
    ]);

    $mailer->send(
        $newEmail,
        'E-posta Adresinizi Doğrulayın — YOUTHLEARN Kariyer',
        $html
    );

    Logger::info("[E-POSTA_DEĞİŞİKLİĞİ] Doğrulama maili gönderildi. Kullanıcı: {$userId} → {$newEmail}");
} catch (Exception $e) {
    // Mail gönderilemese bile token DB'ye yazıldı.
    // Mühendislik Notu: Mail hatası kritik değil; kullanıcı "tekrar gönder" isteyebilir.
    Logger::error("[E-POSTA_DEĞİŞİKLİĞİ] Mail gönderilemedi: " . $e->getMessage());
    Response::error('Doğrulama e-postası gönderilemedi. Lütfen tekrar deneyin.', 500);
}

Response::success([
    'pending_email' => $newEmail,
], "Doğrulama e-postası {$newEmail} adresine gönderildi. 24 saat içinde onaylayın.");
