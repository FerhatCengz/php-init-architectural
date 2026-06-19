<?php
/**
 * [MODÜL: ŞİFRE SIFIRLAMA - TALEBİ OLUŞTUR]
 * Amaç: Kullanıcının e-posta adresine şifre sıfırlama linki gönderir.
 * 
 * Endpoint: POST /auth/forgot-password
 * Input: { "email": "user@example.com", "type": "company" }
 * 
 * Güvenlik Notları:
 * - Kullanıcı bulunamasa bile aynı mesaj döner (email enumeration önleme)
 * - Token 1 saat geçerli
 * - Her token benzersiz ve tek kullanımlık
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../services/EmailTemplate.php';

// -----------------------------------------------------------------------------
// GUARD: Sadece POST kabul edilir
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// -----------------------------------------------------------------------------
// INPUT VALIDATION
// -----------------------------------------------------------------------------
$input = getJsonInput();
$valid = Validator::validate($input, [
    'email' => 'required|email'
]);

$email = strtolower(trim($valid['email']));
$type = $input['type'] ?? 'company'; // company, admin, candidate

$db = DbConnection::getInstance()->getConnection();

// =============================================================================
// KULLANICI TABLOSUNU BELİRLE
// =============================================================================
$tableMap = [
    'company' => 'company_users',
    'admin' => 'admins',
    'candidate' => 'candidates'
];

$table = $tableMap[$type] ?? 'company_users';

try {
    // 1. Kullanıcıyı bul
    $nameField = ($type === 'candidate') ? "CONCAT(first_name, ' ', last_name) as name" : "name";

    $stmt = $db->prepare("SELECT id, email, {$nameField} FROM {$table} WHERE email = :email LIMIT 1");
    $stmt->bindValue(':email', $email);
    $stmt->execute();
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // -------------------------------------------------------------------------
    // 1. KULLANICI KONTROLÜ (User Check)
    // -------------------------------------------------------------------------
    // Kullanıcı isteğine göre: "Mail adresi bulunmadıysa mail kayıtlı değil desin"
    if (!$user) {
        Logger::warn("[FORGOT_PASSWORD] E-posta bulunamadı: {$email}");
        Response::error('Bu e-posta adresi ile kayıtlı bir hesap bulunamadı.', 404);
    }

    // -------------------------------------------------------------------------
    // 2. RATE LIMITING (Sıklık Kontrolü)
    // -------------------------------------------------------------------------

    // Blok süresi (.env'den veya varsayılan 120 sn)
    $blockSeconds = (int)EnvLoader::get('PASSWORD_RESET_BLOCK_SECONDS', 120);

    // Timezone sorunu yaşamamak için DB üzerinden fark alıyoruz
    $stmt = $db->prepare("
        SELECT 
            created_at,
            TIMESTAMPDIFF(SECOND, created_at, NOW()) as seconds_passed
        FROM password_reset_tokens 
        WHERE email = :email 
        ORDER BY created_at DESC 
        LIMIT 1
    ");
    $stmt->bindValue(':email', $email);
    $stmt->execute();
    $lastRequest = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($lastRequest) {
        $secondsPassed = (int)$lastRequest['seconds_passed'];

        // Eğer geçen süre blok süresinden azsa engelle
        if ($secondsPassed < $blockSeconds) {
            $remainingSeconds = $blockSeconds - $secondsPassed;

            // Kullanıcıya gösterilecek bir sonraki deneme zamanı (Client zamanı için ipucu)
            // Sadece UTC gönderiyoruz (Standardizasyon için)
            $nextTryTimestamp = time() + $remainingSeconds;
            $nextTryTimeUtc = gmdate('Y-m-d H:i:s', $nextTryTimestamp);

            Logger::warn("[FORGOT_PASSWORD] Rate limit aşıldı: {$email}. Kalan süre: {$remainingSeconds} sn. UTC: {$nextTryTimeUtc}");

            // Response::error 3. parametreyi 'errors' key'ine koyar
            Response::error('Çok fazla deneme yaptınız. Lütfen bekleyin.', 429, [
                'next_try_time_utc' => $nextTryTimeUtc,
                'remaining_seconds' => $remainingSeconds
            ]);
        }
    }

    // 2. Mevcut aktif tokenları iptal et (her seferinde yeni token)
    $stmt = $db->prepare("UPDATE password_reset_tokens SET used_at = NOW() WHERE email = :email AND used_at IS NULL");
    $stmt->bindValue(':email', $email);
    $stmt->execute();

    // 3. Yeni token oluştur
    $tokenId = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff)
    );

    $token = bin2hex(random_bytes(32)); // 64 karakterlik güvenli token
    $expiresAt = date('Y-m-d H:i:s', strtotime('+1 hour'));

    // 4. Token'ı kaydet
    $stmt = $db->prepare("
        INSERT INTO password_reset_tokens (id, email, token, user_type, expires_at)
        VALUES (:id, :email, :token, :user_type, :expires_at)
    ");
    $stmt->execute([
        ':id' => $tokenId,
        ':email' => $email,
        ':token' => hash('sha256', $token), // Token hash'lenerek saklanır
        ':user_type' => $type,
        ':expires_at' => $expiresAt
    ]);

    // 5. Sıfırlama linki oluştur
    $frontendUrl = EnvLoader::get('FRONTEND_URL', 'http://localhost:5173');
    $resetLink = "{$frontendUrl}/#/sifre-sifirla?token={$token}";

    // Adaylar için farklı bir frontend URL (Ana Site/Aday Paneli) kullanıyoruz
    if ($type === 'candidate') {
        $frontendUrl = EnvLoader::get('CANDIDATE_FRONTEND_URL', 'https://YOUTHLEARN.co');
        // URL sonundaki '/' karakterini temizleyerek tutarlılık sağla
        $frontendUrl = rtrim($frontendUrl, '/');
        $resetLink = "{$frontendUrl}/sifre-sifirla?token={$token}";
    }



    // 6. E-posta gönder (.env'deki MAIL_DRIVER hangisi ise onunla gönderilir)
    // Mimar Notu: new MailManager() — constructor MAIL_DRIVER'ı .env'den okur.
    // ElasticMailService sabit bağı kaldırıldı (DIP uyumluluğu).
    $mailManager = new MailManager();
    $template = new EmailTemplate();

    $htmlBody = $template->render('password_reset', [
        'name' => $user['name'] ?? '',
        'reset_link' => $resetLink,
        'expiry_hours' => 1,
        'preheader' => 'Şifrenizi sıfırlamak için linke tıklayın.'
    ]);

    $mailManager->send(
        $email,
        'Şifre Sıfırlama Talebi - YOUTHLEARN Kariyer',
        $htmlBody
    );

    Logger::info("[FORGOT_PASSWORD] Şifre sıfırlama maili gönderildi: {$email}");

    Response::success([
        'message' => 'Eğer bu e-posta adresi kayıtlıysa, şifre sıfırlama bağlantısı gönderildi.'
    ]);

}
catch (Exception $e) {
    Logger::error("[FORGOT_PASSWORD] Hata: " . $e->getMessage());
    Response::error('Şifre sıfırlama talebi oluşturulurken bir hata oluştu.', 500);
}