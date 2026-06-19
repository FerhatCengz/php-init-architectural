<?php
/**
 * [MODÜL: TOPLU NOT EKLEME]
 * Amaç: Birden fazla adaya toplu not ekler.
 * Güvenlik: JWT + Şirket izolasyonu
 * 
 * Mühendislik Notu: INSERT ... SELECT ile tek sorguda toplu ekleme yapılır.
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$scope = $input['scope'] ?? 'SELECTED';
$content = trim($input['content'] ?? '');

if (empty($content)) {
    Response::error('Not içeriği boş olamaz.', 400);
}

// Not içeriğini ham metin olarak saklarız.
// UI katmanı metni escape ettiği için XSS açısından güvenli render sağlanır.
$contentSanitized = $content;

// Toplu not ekleme (Transaction model katmanında yönetilir)
$model = new Application();

try {
    $addedCount = $model->bulkNote($scope, [
        'application_ids' => $input['application_ids'] ?? [],
        'filters' => $input['filters'] ?? [],
        'exclude_ids' => $input['exclude_ids'] ?? [],
        'author_id' => $user['id'],
        'content' => $contentSanitized
    ], $user['context']['company_id']);

    Logger::info("Toplu Not Başarılı (Scope: $scope): {$addedCount} adaya not eklendi.");
    Response::success(['added_count' => $addedCount], "{$addedCount} adaya not başarıyla eklendi.");

} catch (Exception $e) {
    Logger::error("Toplu not eklenirken hata: " . $e->getMessage());
    Response::error('Notlar eklenirken bir hata oluştu.', 500);
}
