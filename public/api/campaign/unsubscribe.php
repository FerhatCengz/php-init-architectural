<?php

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/Unsubscribe/UnsubscribeTokenService.php';
require_once __DIR__ . '/../../services/Unsubscribe/UnsubscribeRepository.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    exit;
}

header('Content-Type: text/html; charset=UTF-8');

$token = trim($_GET['t'] ?? '');

if ($token === '') {
    http_response_code(400);
    echo renderPage('error', 'Geçersiz bağlantı.');
    exit;
}

$email = UnsubscribeTokenService::validate($token);

if ($email === false) {
    http_response_code(400);
    echo renderPage('error', 'Bu bağlantı geçersiz veya bozulmuş.');
    exit;
}

// ── GET: onay sayfasını göster ────────────────────────────────────────────────
if ($method === 'GET') {
    echo renderConfirmPage($email, $token);
    exit;
}

// ── POST: kullanıcının seçimini işle ─────────────────────────────────────────
$confirm = trim($_POST['confirm'] ?? '');

if ($confirm === 'no') {
    echo renderPage('cancelled', $email);
    exit;
}

if ($confirm !== 'yes') {
    http_response_code(400);
    echo renderPage('error', 'Geçersiz istek.');
    exit;
}

try {
    $db         = DbConnection::getInstance()->getConnection();
    $repository = new UnsubscribeRepository($db);
    $repository->add('email', $email, 'user_request');
} catch (Throwable $e) {
    Logger::error('[UNSUBSCRIBE] DB hatası: ' . $e->getMessage());
    http_response_code(500);
    echo renderPage('error', 'Bir hata oluştu, lütfen daha sonra tekrar deneyin.');
    exit;
}

echo renderPage('success', $email);

// ─────────────────────────────────────────────────────────────────────────────

function renderConfirmPage(string $email, string $token): string
{
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safeToken = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');

    return <<<HTML
    <!DOCTYPE html>
    <html lang="tr">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Aboneliği İptal Et</title>
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body {
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
                background: #f8fafc;
                display: flex;
                align-items: center;
                justify-content: center;
                min-height: 100vh;
                padding: 1rem;
            }
            .card {
                background: #fff;
                border-radius: 12px;
                box-shadow: 0 1px 3px rgba(0,0,0,.08), 0 4px 16px rgba(0,0,0,.06);
                padding: 2.5rem 2rem;
                max-width: 440px;
                width: 100%;
                text-align: center;
            }
            .icon {
                width: 56px; height: 56px;
                border-radius: 50%;
                background: #f59e0b1a;
                color: #f59e0b;
                font-size: 1.5rem;
                display: flex;
                align-items: center;
                justify-content: center;
                margin: 0 auto 1.25rem;
            }
            h1 { font-size: 1.25rem; color: #0f172a; margin-bottom: .5rem; }
            p  { font-size: .9375rem; color: #64748b; line-height: 1.6; margin-bottom: 1.75rem; }
            .email { font-weight: 600; color: #0f172a; }
            .actions { display: flex; gap: .75rem; justify-content: center; }
            button {
                padding: .625rem 1.5rem;
                border-radius: 8px;
                font-size: .9375rem;
                font-weight: 500;
                cursor: pointer;
                border: none;
                transition: opacity .15s;
            }
            button:hover { opacity: .85; }
            .btn-yes { background: #ef4444; color: #fff; }
            .btn-no  { background: #f1f5f9; color: #475569; }
        </style>
    </head>
    <body>
        <div class="card">
            <div class="icon">?</div>
            <h1>Aboneliği İptal Et</h1>
            <p>
                <span class="email">{$safeEmail}</span> adresini
                e-posta listesinden çıkarmak istediğinize emin misiniz?
            </p>
            <form method="POST" action="?t={$safeToken}" class="actions">
                <button type="submit" name="confirm" value="no"  class="btn-no">Hayır, kalmak istiyorum</button>
                <button type="submit" name="confirm" value="yes" class="btn-yes">Evet, çıkar</button>
            </form>
        </div>
    </body>
    </html>
    HTML;
}

function renderPage(string $type, string $detail): string
{
    $configs = [
        'success'   => ['Aboneliğiniz İptal Edildi',        '✓', '#22c55e'],
        'cancelled' => ['Abonelik İptal Edilmedi',           '✗', '#64748b'],
        'error'     => ['İşlem Başarısız',                   '✕', '#ef4444'],
    ];

    [$title, $icon, $color] = $configs[$type] ?? $configs['error'];

    $message = match ($type) {
        'success'   => htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . ' adresi e-posta listesinden çıkarıldı.',
        'cancelled' => htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . ' adresi e-posta listesinde kalmaya devam edecek.',
        default     => htmlspecialchars($detail, ENT_QUOTES, 'UTF-8'),
    };

    return <<<HTML
    <!DOCTYPE html>
    <html lang="tr">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{$title}</title>
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body {
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
                background: #f8fafc;
                display: flex;
                align-items: center;
                justify-content: center;
                min-height: 100vh;
                padding: 1rem;
            }
            .card {
                background: #fff;
                border-radius: 12px;
                box-shadow: 0 1px 3px rgba(0,0,0,.08), 0 4px 16px rgba(0,0,0,.06);
                padding: 2.5rem 2rem;
                max-width: 420px;
                width: 100%;
                text-align: center;
            }
            .icon {
                width: 56px; height: 56px;
                border-radius: 50%;
                background: {$color}1a;
                color: {$color};
                font-size: 1.5rem;
                font-weight: 700;
                display: flex;
                align-items: center;
                justify-content: center;
                margin: 0 auto 1.25rem;
            }
            h1 { font-size: 1.25rem; color: #0f172a; margin-bottom: .5rem; }
            p  { font-size: .9375rem; color: #64748b; line-height: 1.6; }
        </style>
    </head>
    <body>
        <div class="card">
            <div class="icon">{$icon}</div>
            <h1>{$title}</h1>
            <p>{$message}</p>
        </div>
    </body>
    </html>
    HTML;
}
