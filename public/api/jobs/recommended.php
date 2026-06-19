<?php
/**
 * [MODÜL: ADAY İÇİN AKILLI İLAN ÖNERİLERİ]
 * Amaç: Adayın, kayıtlı özelliklerine (Üniversite Bölümü vs) en uygun aktif yayınlanan ilanları filtreler ve listeler.
 * Önceliklendirme: "İlanı Öne Çıkar" (is_featured = 1) reklam hizmeti alan ilanları her zaman en başa yerleştirir.
 * Güvensizlik Önlemi: Sorgu dışarıdan alınan bir aday ID ile değil, JWT token loginiyle (%100 güvenli) yapılır.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// 1. JWT Doğrulaması (Sadece 'candidate' rolü erişebilir)
$user = requireAuth(['candidate']);
$candidateId = $user['id'];

// 2. Adayın Güncel Profil Verilerini (Bölüm vd.) Getirme
require_once __DIR__ . '/../../models/Candidate.php';
$candidateModel = new Candidate();
$candidateProfile = $candidateModel->entity_readById($candidateId);

if (!$candidateProfile) {
    Response::error('Aday profili bulunamadı.', 404);
}

// 3. İlanları (Önerilen) Sorgulama
require_once __DIR__ . '/../../models/Job.php';
$jobModel = new Job();

$params = [
    'limit' => isset($_GET['limit']) ? (int)$_GET['limit'] : 5,
    'offset' => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
];

try {
    $result = $jobModel->getRecommendedJobsForCandidate($candidateProfile, $params);

    // 4. Yanıt
    Response::success([
        'jobs' => $result['data'],
        'pagination' => [
            'total' => $result['meta']['total'] ?? 0,
            'limit' => $params['limit'],
            'offset' => $params['offset']
        ]
    ], 'Sizin için önerilen fırsatlar başarıyla listelendi.', 200);

} catch (\Exception $e) {
    error_log("[HATA] Aday Akıllı İlan Önerileri: " . $e->getMessage());
    Response::error('Önerilen ilanlar getirilirken bir hata oluştu.', 500);
}
