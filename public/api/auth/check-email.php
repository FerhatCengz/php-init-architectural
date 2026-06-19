<?php
/**
 * [MODÜL: ADAY MAİL KONTROLÜ]
 * Amaç: Adayın sisteme kayıtlı olup olmadığını ve mail adresinin onaylı olup olmadığını public şekilde kontrol eder.
 * Mimar Notu: Bu uç Auth (JWT) gerektirmez. Login öncesi akışlar için (örn. şifremi unuttum / login ekranı yönlendirmesi) kullanılır.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$email = $_GET['email'] ?? null;

// XSS / Injection Koruması & Format Doğrulaması
if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Lütfen geçerli bir e-posta adresi giriniz.', 400);
}

require_once __DIR__ . '/../../models/Candidate.php';
$candidateModel = new Candidate();

$candidate = $candidateModel->findByEmail($email);

if (!$candidate) {
    // Aday bulunamadı
    Response::success([
        'is_registered' => false,
        'is_verified' => false
    ], 'Aday bulunamadı.', 200);
} else {
    // Aday bulundu
    $isVerified = !empty($candidate['email_verified_at']);
    Response::success([
        'is_registered' => true,
        'is_verified' => $isVerified
    ], 'Sorgulama başarılı.', 200);
}
