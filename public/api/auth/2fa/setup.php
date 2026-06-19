<?php
/**
 * [API: 2FA SETUP]
 * Amaç: Kullanıcı için yeni bir TOTP secret oluşturur ve QR kodu döner.
 * Auth: Login olmuş kullanıcı (Token gerekli)
 * Method: POST
 */
require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/OtpService.php';

// 1. Auth Kontrolü
$user = requireAuth();

// 2. Halihazırda 2FA aktif mi?
// İsteğe bağlı: Eğer aktifse tekrar setup yapmasına izin verilsin mi? Güvenlik için şifre istenmeli.
// Şimdilik direkt izin veriyoruz ama frontend uyarmalı.

$otpService = new OtpService();

// 3. Secret Oluştur
// Label olarak kullanıcının email'ini kullanıyoruz
$secretData = $otpService->generateSecret($user['email']);

// 4. Yanıt Dön
// Kullanıcı bu secret'ı henüz onaylamadı (enable etmedi), sadece oluşturduk.
// Frontend bu secret ve URI ile QR kod gösterecek.
// Kullanıcı kodu girince /enable endpoint'ine gidecek.

Response::success([
    'secret' => $secretData['secret'],
    'qr_uri' => $secretData['uri'],
    'message' => 'Lütfen bu QR kodu authenticator uygulamanızla tarayın ve kodu girin.'
]);
