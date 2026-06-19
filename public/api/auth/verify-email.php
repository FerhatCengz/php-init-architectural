<?php
/**
 * [API: E-POSTA DOĞRULAMA]
 * Amaç: Kullanıcının e-posta adresini doğrular ve sonuç UI sayfasını döndürür.
 * Güvenlik: Token kontrolü yapar.
 */
require_once __DIR__ . '/../common.php';

$input = $_GET; // GET request ile gelir
$token = $input['token'] ?? null;
$email = $input['email'] ?? null;
$redirectUrl = $input['redirect_url'] ?? null;

$frontendUrl = EnvLoader::get('CANDIDATE_FRONTEND_URL', 'https://YOUTHLEARN.co');
// Eğer dışarıdan bir redirect_url gelmemişse, varsayılan loginUrl = null (sayaç devreye girmez)
// Ama kullanıcı butona tıklasın diye varsayılan bir $defaultActionUrl tutabiliriz.
$defaultActionUrl = rtrim($frontendUrl, '/') . '/login';

// Yardımcı Fonksiyon: HTML Yanıt Döndür
function renderView($type, $title, $message, $targetUrl = null, $autoRedirect = false)
{
    global $frontendUrl, $defaultActionUrl; // $defaultActionUrl'ı global olarak ekledik
    $logo = 'https://YOUTHLEARNcdn.doracdn.com/YOUTHLEARN/short-logo.png';
    $primaryColor = '#f36433';

    $iconMap = [
        'success' => '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>',
        'error' => '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>',
        'warning' => '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#F59E0B" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>'
    ];
    $icon = $iconMap[$type] ?? $iconMap['warning'];

    $redirectScript = '';
    $redirectText = '';
    // Yönlendirilecek bir URL varsa kullanıcılara butonda bunu göster
    $actionUrl = $targetUrl ? $targetUrl : $defaultActionUrl;

    // Sadece oto-yönlendirme istendiyse ve bir URL varsa sayacı çalıştır
    if ($autoRedirect && $targetUrl) {
        $redirectScript = "
            let seconds = 5;
            const counterEl = document.getElementById('counter');
            setInterval(() => {
                seconds--;
                if(seconds > 0 && counterEl) {
                    counterEl.textContent = seconds;
                }
                if(seconds === 0) {
                    window.location.href = '{$targetUrl}';
                }
            }, 1000);
        ";
        $redirectText = "<p class='text-sm text-gray-500 mt-4'><span id='counter'>5</span> saniye içinde yönlendiriliyorsunuz...</p>";
    }

    header('Content-Type: text/html; charset=utf-8');

    echo <<<HTML
    <!DOCTYPE html>
    <html lang="tr">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>E-posta Doğrulama - YOUTHLEARN Kariyer</title>
        <style>
            @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap');
            body { margin: 0; padding: 0; font-family: 'Inter', sans-serif; background-color: #F3F4F6; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
            .card { background: #FFFFFF; border-radius: 16px; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05); padding: 40px 32px; max-width: 480px; width: 100%; text-align: center; margin: 20px; box-sizing: border-box; }
            .logo { max-height: 48px; margin-bottom: 32px; }
            .icon-wrapper { margin-bottom: 24px; display: flex; justify-content: center; }
            .title { font-size: 24px; font-weight: 700; color: #111827; margin-bottom: 12px; margin-top: 0; }
            .message { font-size: 16px; line-height: 1.5; color: #4B5563; margin-bottom: 32px; }
            .btn { display: inline-block; background-color: {$primaryColor}; color: #FFFFFF; font-weight: 600; text-decoration: none; padding: 12px 24px; border-radius: 8px; transition: background-color 0.2s; }
            .btn:hover { background-color: #d14a1c; }
            .text-sm { font-size: 14px; }
            .text-gray-500 { color: #6B7280; }
            .mt-4 { margin-top: 16px; }
        </style>
    </head>
    <body>
        <div class="card">
            <a href="{$frontendUrl}"><img src="{$logo}" alt="YOUTHLEARN Kariyer" class="logo"></a>
            <div class="icon-wrapper">
                {$icon}
            </div>
            <h1 class="title">{$title}</h1>
            <p class="message">{$message}</p>
            <a href="{$actionUrl}" class="btn">Devam Et</a>
            {$redirectText}
        </div>
        <script>
            {$redirectScript}
        </script>
    </body>
    </html>
    HTML;
    exit;
}

if (!$token || !$email) {
    renderView('error', 'Geçersiz İstek', 'Doğrulama adresi eksik veya hatalı parametreler içeriyor.', $frontendUrl);
}

$db = DbConnection::getInstance()->getConnection();

$tables = ['company_users', 'candidates', 'admins'];
$foundUser = null;
$foundTable = null;

foreach ($tables as $table) {
    $stmt = $db->prepare("SELECT id FROM {$table} WHERE email = :email AND verification_token = :token");
    $stmt->execute([':email' => $email, ':token' => $token]);
    if ($user = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $foundUser = $user;
        $foundTable = $table;
        break;
    }
}

if (!$foundUser) {
    // Belki de daha önce başka bir hesap türünde doğruladı?
    $isVerifiedElsewhere = false;
    foreach ($tables as $table) {
        $checkStmt = $db->prepare("SELECT id, email_verified_at FROM {$table} WHERE email = :email LIMIT 1");
        $checkStmt->execute([':email' => $email]);
        $exists = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($exists && !empty($exists['email_verified_at'])) {
            $isVerifiedElsewhere = true;
            break;
        }
    }

    if ($isVerifiedElsewhere) {
        renderView('success', 'Zaten Doğrulandı', 'E-posta adresiniz daha önce başarıyla doğrulanmış. Giriş yapabilirsiniz.', $redirectUrl, !empty($redirectUrl));
    } else {
        renderView('error', 'Geçersiz Bağlantı', 'Doğrulama bağlantısı geçersiz, hatalı veya süresi dolmuş. Lütfen giriş sayfasından yeni bir doğrulama e-postası talep ediniz.');
    }
}

// Güncelle
try {
    $stmt = $db->prepare("UPDATE {$foundTable} SET email_verified_at = NOW(), verification_token = NULL WHERE id = :id");
    $stmt->execute([':id' => $foundUser['id']]);

    renderView('success', 'Hesap Doğrulandı!', 'E-posta adresiniz başarıyla doğrulandı. Artık platforma giriş yapabilirsiniz.', $redirectUrl, !empty($redirectUrl));
} catch (Exception $e) {
    Logger::error("Doğrulama hatası: " . $e->getMessage());
    renderView('error', 'Hata Oluştu', 'Doğrulama işlemi sırasında beklenmeyen bir hata oluştu. Lütfen daha sonra tekrar deneyin.');
}
