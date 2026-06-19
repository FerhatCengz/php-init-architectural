<?php
/**
 * [MODÜL: BAŞVURU DURUMU SORGULAMA]
 * Amaç: Adayın belirli bir ilana daha önceden başvuru yapıp yapmadığını kontrol eder.
 * Kullanım Yeri: Aday panelinde (Public) iş ilanı detay sayfasındaki "Başvur" vs "Zaten Başvurdunuz" butonu statüsünü belirlemek için kullanılır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/Application.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Sadece GET metoduna izin verilir.', 405);
}

// 1. JWT Yetkilendirme Kontrolü
$user = requireAuth();

if (!isset($user['scope']) || $user['scope'] !== 'candidate') {
    Response::error('Bu işlemi gerçekleştirmek için Aday olarak giriş yapmalısınız.', 403);
}

// 2. Parametre Kontrolü
if (!isset($_GET['job_id']) || empty(trim($_GET['job_id']))) {
    Response::error('Eksik parametre: job_id zorunludur.', 400);
}

$jobId = trim($_GET['job_id']);
$candidateId = $user['id'];

// 3. Veritabanından Başvuru Sorgusu
$model = new Application();
$hasApplied = $model->hasApplication($jobId, $candidateId, null);

Response::success([
    'has_applied' => $hasApplied
]);
