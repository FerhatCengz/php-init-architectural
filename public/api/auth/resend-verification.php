<?php
/**
 * [API: E-POSTA DOĞRULAMASINI YENİDEN GÖNDER]
 * Amaç: Kullanıcı eğer sistemden gelen ilk e-postayı almadıysa, 5 dakikada bir 
 * yeniden doğrulama maili isteyebilir. Spam ve yükü önlemek için Rate Limiting içerir.
 */
require_once __DIR__ . '/../common.php';

// JSON Input okuma mekanizmasını common altındaki standart yapıya geçir
$input = getJsonInput();
$email = $input['email'] ?? null;
$redirectUrl = $input['redirect_url'] ?? null;

if (!$email) {
    Response::error('E-posta adresi zorunludur.', 400);
}

require_once __DIR__ . '/../../models/Candidate.php';
require_once __DIR__ . '/../../models/CompanyUser.php';
require_once __DIR__ . '/../../models/Admin.php';

$models = [
    new Candidate(),
    new CompanyUser(),
    new Admin()
];

$foundUser = null;
$foundModel = null;

// Hangi modelde doğrulanMAmış kayıt olduğunu bul (Çakışan e-postalar için öncelikli)
foreach ($models as $model) {
    if ($user = $model->getUnverifiedForResend($email)) {
        $foundUser = $user;
        $foundModel = $model;
        break;
    }
}

// Eğer doğrulanmamış bir kayıt bulunamadıysa: 
// Ya hepsi zaten doğrulanmıştır, ya da bu e-posta hiç kayıtlı değildir.
if (!$foundUser) {
    $isVerifiedElsewhere = false;
    foreach ($models as $model) {
        if ($model->findByEmail($email)) {
            $isVerifiedElsewhere = true;
            break;
        }
    }

    if ($isVerifiedElsewhere) {
        Response::error('Bu e-posta hesabı zaten doğrulanmış. Lütfen giriş yapın.', 400);
    }
    else {
        Response::error('Bu e-posta adresi sisteme kayıtlı değil.', 404);
    }
}

// -------------------------------------------------------------------------
// RATE LIMITING (Sıklık Kontrolü - 5 Dakika)
// -------------------------------------------------------------------------
$blockSeconds = 0; // 5 dakika
$secondsPassed = (int)$foundUser['seconds_passed'];

if ($secondsPassed < $blockSeconds) {
    $remaining = $blockSeconds - $secondsPassed;
    $minutes = ceil($remaining / 60);
    Logger::warn("[RESEND_VERIFY] Rate limit aşıldı: {$email}. Kalan: {$remaining} sn.");
    Response::error("Çok sık istek gönderiyorsunuz. Lütfen {$minutes} dakika bekleyip tekrar deneyin.", 429, [
        'remaining_seconds' => $remaining
    ]);
}

// Yeni Bir Doğrulama Token'ı Oluştur
$verificationToken = bin2hex(random_bytes(32));
$hashedToken = hash('sha256', $verificationToken);

try {
    // Veritabanını güncelleştir (bu işlem updated_at değerini otomatik son zamana çekecektir)
    $foundModel->entity_update($foundUser['id'], [
        'verification_token' => $hashedToken
    ]);

    // Dinamik URL Belirleme Mantığı (platform-register'daki yapı)
    $apiUrl = rtrim(EnvLoader::get('VITE_YS_API', 'http://localhost/YOUTHLEARN_ats/public/api'), '/');
    if (empty(EnvLoader::get('VITE_YS_API'))) {
        $apiUrl = rtrim(EnvLoader::get('PLATFORM_WEB_URL', 'http://localhost/YOUTHLEARN_ats/public/api'), '/');
        if (!str_ends_with($apiUrl, '/api')) {
            $apiUrl .= '/api';
        }
    }

    $verifyLink = $apiUrl . '/auth/verify-email.php?token=' . urlencode($hashedToken) . '&email=' . urlencode($foundUser['email']);

    // Doğrulama Ekranından Sonra Nereye Yönlendirelim?
    $targetRedirect = !empty($redirectUrl) ? $redirectUrl : EnvLoader::get('CANDIDATE_FRONTEND_URL');
    $verifyLink .= '&redirect_url=' . urlencode($targetRedirect);

    // E-Posta Servisleri
    require_once __DIR__ . '/../../services/Mail/MailManager.php';
    require_once __DIR__ . '/../../services/EmailTemplate.php';

    $mailer = new MailManager();
    $template = new EmailTemplate();

    $name = $foundUser['name'] ?? 'Değerli Kullanıcımız';

    $html = $template->render('email_verification', [
        'name' => $name,
        'verify_link' => $verifyLink
    ]);

    $mailer->send(
        $foundUser['email'],
        'E-posta Hesabınızı Doğrulayın - YOUTHLEARN Kariyer',
        $html
    );

    Response::success([], 'Doğrulama bağlantısı e-posta adresinize tekrar gönderildi. Lütfen spam kutunuzu da kontrol edin.');
}
catch (Exception $e) {
    Logger::error("Resend Verification Başarısız: " . $e->getMessage());
    Response::error('Doğrulama maili gönderilirken bir hata oluştu. Lütfen daha sonra tekrar deneyin.', 500);
}