<?php
// public/api/jobs/my-list.php
// Şirketlerim İlanları (Özel Endpoint)
// Sadece giriş yapmış şirket kullanıcısının kendi ilanlarını listeler.

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Sadece şirket yetkilileri veya adminler (kendi adına işlem yapanlar)
if ($user['scope'] !== 'company') {
    // Admin ise ve company_id gönderiyorsa belki izin verilebilir ama
    // "my-list" mantığında adminin kendi ilanı olmaz.
    // Yine de token context'inde company_id varsa devam etsin.
    if (empty($user['context']['company_id'])) {
        Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
    }
}

$companyId = $user['context']['company_id'];
$params = $_GET;

$pinContext = strtoupper(trim((string) ($params['pin_context'] ?? 'PANEL')));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    $pinContext = 'PANEL';
}

// Zorunlu olarak company_id'yi override et
$params['company_id'] = $companyId;
$params['with_conversion_rate'] = true;
$params['pin_context'] = $pinContext;

// Varsayılan "Tümü" listesi arşiv kayıtlarını göstermez.
// Arşivden çıkarma için UI status=ARSIV filtresi gönderir ve bu kural devre dışı kalır.
if (empty($params['status'])) {
    $params['exclude_archived'] = true;
}

$model = new Job();
$result = $model->searchAndPaginate($params);

// Sonuçları dönerken extra yetki kontrolüne gerek yok çünkü zaten company_id ile filtreledik.
Response::success($result);
