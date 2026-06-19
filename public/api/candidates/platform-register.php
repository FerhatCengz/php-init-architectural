<?php
/**
 * [MODÜL: PLATFORM KAYIT]
 * Endpoint: POST /api/candidates/platform-register
 * 
 * Amaç: Platform üzerinden aday kaydı oluşturur.
 * Sadece temel bilgiler (ad, soyad, e-posta) zorunludur.
 * Şifre opsiyoneldir — girilmezse 8 karakterlik basit şifre otomatik üretilir.
 * 
 * Mimar Notu: Bu endpoint, tam profil gerektiren `create.php`'den farklı olarak
 * hızlı kayıt (quick register) senaryosu için tasarlanmıştır. Kullanıcı profil
 * detaylarını (telefon, üniversite vb.) daha sonra profilinden tamamlayabilir.
 * 
 * Güvenlik:
 * - E-posta uniqueness kontrolü (Duplicate entry engellenir)
 * - Şifre bcrypt ile hashlenir
 * - SQL Injection koruması (Parametre binding — model katmanında)
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../services/EmailTemplate.php';

// GUARD: Sadece POST kabul edilir
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

// 1. Girdi Doğrulama — Sadece temel alanlar zorunlu
$rules = [
    'first_name' => 'required',
    'last_name' => 'required',
    'email' => 'required|email'
];

// Şifre gönderildiyse minimum uzunluk ve eşleşme kontrolü uygula
if (!empty($input['password'])) {
    $rules['password'] = 'min:6';
    $rules['confirm_password'] = 'required|same:password';
}

$valid = Validator::validate($input, $rules, [
    'first_name' => 'Ad',
    'last_name' => 'Soyad',
    'email' => 'E-posta',
    'password' => 'Şifre',
    'confirm_password' => 'Şifre tekrarı'
]);

// Database modeline gitmeden önce confirm_password bilgisini temizle (Tabloda karşılığı yok)
if (isset($valid['confirm_password'])) {
    unset($valid['confirm_password']);
}

// 2. Duplicate E-posta Kontrolü (Defensive)
$model = new Candidate();
if ($model->findByEmail($valid['email'])) {
    Response::error('Bu e-posta adresi zaten kayıtlı.', 409);
}

// 3. Şifre Yönetimi — Girilmemişse 8 karakterlik basit şifre üret
$generatedPassword = null;
if (empty($input['password'])) {
    $generatedPassword = PasswordService::generateSimplePassword(8);
    $valid['password'] = $generatedPassword;
}
else {
    $valid['password'] = $input['password'];
}

// 4. Şifre Hashleme (bcrypt — industry standard)
$valid['password_hash'] = password_hash($valid['password'], PASSWORD_BCRYPT);
unset($valid['password']);

// 5. E-posta Doğrulama Token'ı Üret
$verificationToken = bin2hex(random_bytes(32));
$valid['verification_token'] = hash('sha256', $verificationToken); // Hashlenerek tabloya yazılır

// 6. Kayıt Oluştur
try {
    $id = $model->entity_create($valid);

    if (!$id) {
        Response::error('Kayıt oluşturulamadı. Lütfen tekrar deneyin.', 500);
    }

    // 7. Doğrulama E-postası Gönder (Arka Planda/Try-Catch içinde)
    try {
        // Eğer PLATFORM_WEB_URL veya VITE_YS_API içinde /api varsa çift api olmasını engelle
        $apiUrl = rtrim(EnvLoader::get('VITE_YS_API', 'http://localhost/YOUTHLEARN_ats/public/api'), '/');
        // Eğer VITE_YS_API tanımlı değilse ve fallback'ten de değer gelmiyorsa PLATFORM_WEB_URL'e bak
        if (empty(EnvLoader::get('VITE_YS_API'))) {
            $apiUrl = rtrim(EnvLoader::get('PLATFORM_WEB_URL', 'http://localhost/YOUTHLEARN_ats/public/api'), '/');
            if (!str_ends_with($apiUrl, '/api')) {
                $apiUrl .= '/api';
            }
        }

        $verifyLink = $apiUrl . '/auth/verify-email.php?token=' . urlencode($valid['verification_token']) . '&email=' . urlencode($valid['email']);

        // Platform kaydı sonrasında doğrulama ekranından nereye yönlendirileceği belirlenir
        $redirectUrl = EnvLoader::get('CANDIDATE_FRONTEND_URL') . "/giris-yap";
        $verifyLink .= '&redirect_url=' . urlencode($redirectUrl);

        $mailer = new MailManager();
        $template = new EmailTemplate();

        $html = $template->render('email_verification', [
            'name' => trim($valid['first_name'] . ' ' . $valid['last_name']),
            'verify_link' => $verifyLink
        ]);

        $mailer->send(
            $valid['email'],
            'Hesabınızı Doğrulayın — YOUTHLEARN Kariyer',
            $html
        );
        Logger::info("[PLATFORM_REGISTER_MAIL] Doğrulama maili gönderildi: {$valid['email']}");
    }
    catch (Exception $mailEx) {
        Logger::error("[PLATFORM_REGISTER_MAIL] Doğrulama maili gönderilemedi: {$valid['email']} - Hata: " . $mailEx->getMessage());
    // Mail gitmese bile kayıt başarılı sayılır
    }

    $responseData = ['id' => $id];

    // Otomatik üretilen şifreyi yanıta ekle (Frontend göstersin veya e-posta ile bildirilsin)
    if ($generatedPassword) {
        $responseData['generated_password'] = $generatedPassword;
    }

    Logger::info("[PLATFORM_REGISTER] Yeni aday kaydı oluşturuldu: {$valid['email']} (ID: {$id})");

    Response::success($responseData, 'Kayıt başarıyla oluşturuldu.', 201);

}
catch (Exception $e) {
    $refId = time();
    Logger::error("[PLATFORM_REGISTER_ERROR] (Ref: {$refId}): " . $e->getMessage());

    // Duplicate entry PDO hatası yakalama (Race condition koruması)
    if (strpos($e->getMessage(), 'Duplicate entry') !== false) {
        Response::error('Bu e-posta adresi zaten kayıtlı.', 409);
    }

    Response::error("Kayıt sırasında bir hata oluştu. (Ref: {$refId})", 500);
}