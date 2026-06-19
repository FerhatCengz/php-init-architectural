<?php
// public/api/company/team/create.php

require_once __DIR__ . '/../../common.php';
// Mimar Notu: Bu dosya api/company/team/ altında — services'a ulaşmak için 3 seviye üst (../../../)
require_once __DIR__ . '/../../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../../services/EmailTemplate.php';

// 1. Yetki: Sadece OWNER ekleyebilir (veya ADMIN de ekleyebilir, kurala göre değişir)
// Kullanıcı isteğinde: "Ana hesabı ele alan kişi... ekip üyelerine erişim verebileceği"
// 1. Yetki: Takım Yönetimi İzni (Create)
$user = AuthMiddleware::hasPermission(RoleManager::PERM_TEAM_MANAGE);

// 2. Girdi
$input = getJsonInput();
$valid = Validator::validate($input, [
    'email' => 'required|email',
    'name' => 'required',
    'role' => 'required' // JOB_MANAGER, EVENT_MANAGER, ADMIN
]);

// Rol Kontrolü (Role artık bir array olmalı)
if (!is_array($valid['role'])) {
    Response::error("Role alanı bir liste olmalıdır. Örn: ['JOB_MANAGER']", 400);
}

// Atanabilir roller hesap TÜRÜNE göre belirlenir. Tür JWT'den değil DB'den canlı
// çözülür (bayat/manipüle token bypass edemez). Kulüpte JOB_MANAGER atanamaz.
$companyType = AuthMiddleware::resolveCompanyType($user['context']['company_id'] ?? null);
$allowedRoles = RoleManager::assignableRolesForType($companyType);
// Tüm seçilen rollerin allowedRoles içinde olup olmadığını kontrol et
if (array_diff($valid['role'], $allowedRoles)) {
    Response::error("Geçersiz rol tespit edildi. İzin verilenler: " . implode(', ', $allowedRoles), 400);
}

// 3. E-posta kullanımda mı? (Unique constraint hatasını önceden yakala)
$model = new CompanyUser();
if ($model->findByEmail($valid['email'])) {
    Response::error('Bu e-posta adresi zaten bir takım üyesine ait.', 409);
}

// 4. Kayıt
// Not: Şifre artık admin tarafından belirlenmiyor. 
// Geçici olarak random bir şifre atıyoruz, kullanıcı daveti kabul edince kendi şifresini belirleyecek.
$tempPassword = bin2hex(random_bytes(16));

$data = [
    'company_id' => $user['context']['company_id'], // JWT context içinden
    'name' => $valid['name'],
    'email' => $valid['email'],
    'password_hash' => password_hash($tempPassword, PASSWORD_BCRYPT),
    'role' => ($roleJson = json_encode($valid['role'])), // JSON olarak kaydet
    'title' => $input['title'] ?? null,
    'verification_token' => ($token = bin2hex(random_bytes(32))),
    'email_verified_at' => null // Yeni kullanıcılar doğrulanmamış başlar
];
Logger::info("DEBUG Team Create Role JSON: " . $roleJson);
Logger::info("DEBUG Team Create Role Raw: " . print_r($valid['role'], true));

$id = $model->entity_create($data);

if ($id) {
    // 5. Davet E-postası Gönder (.env'deki MAIL_DRIVER hangisi ise onunla)
    try {
        $verifyLink = EnvLoader::get('FRONTEND_URL') . '/#/davet-kabul?token=' . $token . '&email=' . urlencode($valid['email']);
        $mailManager = new MailManager();
        $template = new EmailTemplate();

        // Mimar Notu: EmailTemplate::render ile inline HTML kaldırıldı — SRP uyumu.
        // team_invite template yoksa fallback HTML kullanılır.
        try {
            $htmlBody = $template->render('team_invite', [
                'inviter_name' => $user['name'] ?? '',
                'company_name' => $user['context']['company_name'] ?? '',
                'verify_link' => $verifyLink,
                'recipient_name' => $valid['name'],
            ]);
        } catch (Exception $tplEx) {
            // Fallback: template yoksa minimal HTML (güvenli).
            // Mimar Notu: Template hatası mail'i engellememelidir.
            Logger::warn("[TEAM_INVITE] EmailTemplate render hatası, fallback HTML kullanılıyor: " . $tplEx->getMessage());
            $htmlBody = '<p>' . htmlspecialchars($user['name'] ?? '') . ' sizi '
                . htmlspecialchars($user['context']['company_name'] ?? '') . " ekibine davet etti.</p>"
                . '<p><a href="' . htmlspecialchars($verifyLink) . '">Daveti Kabul Et</a></p>';
        }

        $mailManager->send(
            $valid['email'],
            'YOUTHLEARN Kariyer - Ekip Daveti',
            $htmlBody
        );

        Logger::info("[TEAM_INVITE] Davet maili gönderildi: " . $valid['email']);
    } catch (Exception $e) {
        Logger::error("[TEAM_INVITE] Davet maili gönderilemedi: " . $e->getMessage());
        // Mail gitmese bile kullanıcı oluştu, manuel doğrulama yapılabilir.
    }

    Response::success(['id' => $id], 'Davet gönderildi. Kullanıcı e-postasındaki link ile parolasını belirleyebilir.', 201);
} else {
    Response::error('Kayıt sırasında hata oluştu.', 500);
}
