<?php
/**
 * [MODÜL: BAŞVURU DETAY]
 * Amaç: Tek başvurunun detayını aday, pipeline ve ilan bilgileriyle döner.
 * Güvenlik: JWT + Şirket izolasyonu
 * 
 * Mühendislik Notu: Görüntülenen başvuru otomatik olarak "is_viewed" olarak işaretlenir.
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

// Detay sorgusu (SQL bilgisi model katmanında)
$model = new Application();
$app = $model->getDetailWithCandidate($id);

if (!$app) {
    Response::error('Başvuru bulunamadı.', 404);
}

if ($app['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu başvuruyu görüntüleme yetkiniz yok.', 403);
}

// Otomatik görüntülendi işareti
if (!$app['is_viewed']) {
    $model->markViewed($id);
    $app['is_viewed'] = true;
}

// JSON decode
if ($app['socials']) {
    $app['socials'] = json_decode($app['socials'], true);
}

// Yapılandır
$response = [
    'application_id' => $app['application_id'],
    'rating' => (int) $app['rating'],
    'is_favorite' => (bool) $app['is_favorite'],
    'is_viewed' => (bool) $app['is_viewed'],
    'resume_url' => $app['default_resume'],
    'cover_letter' => $app['cover_letter'],
    'rejection_reason' => $app['rejection_reason'],
    'applied_at' => $app['applied_at'],
    'updated_at' => $app['updated_at'],
    'candidate' => [
        'id' => $app['candidate_id'],
        'first_name' => $app['first_name'],
        'last_name' => $app['last_name'],
        'email' => $app['email'],
        'phone' => $app['phone'],
        'avatar_url' => $app['avatar_url'],
        'university' => $app['university'],
        'department' => $app['department'],
        'grade' => $app['grade'],
        'graduation_year' => $app['graduation_year'],
        'gender' => $app['gender'],
        'socials' => $app['socials'],
        'default_resume' => $app['default_resume']
    ],
    'pipeline' => [
        'id' => $app['pipeline_id'],
        'name' => $app['pipeline_name'],
        'color' => $app['pipeline_color'],
        'type' => $app['pipeline_type']
    ],
    'job' => [
        'id' => $app['job_id'],
        'title' => $app['job_title'],
        'slug' => $app['job_slug']
    ]
];

// 8. Ön Eleme Sorularını ve Yanıtlarını API Çıktısına Ekleme
require_once __DIR__ . '/../../models/ApplicationAnswer.php';
$answerModel = new ApplicationAnswer();
$response['answers'] = $answerModel->getAnswersByApplication($id);

Response::success($response);
