<?php
/**
 * [API: Ödül Blokları Getirme]
 * 
 * Amaç: Belirli bir şirkete ait ödül bloklarını sıralı şekilde döndürür.
 * URL: GET /api/companies/get_award_blocks.php?company_id={id}
 * 
 * Güvenlik Notu: Şirket profil sayfasında anonim kullanıcılara da gösterilir.
 * AuthHandler zorunlu değildir, ancak geçerli bir company_id şarttır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CompanyAwardBlock.php';
require_once __DIR__ . '/../../helpers/CdnUrlHelper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $_GET['company_id'] ?? null;

if (!$companyId) {
    Response::error('company_id parametresi zorunludur.', 400);
}

try {
    $model = new CompanyAwardBlock();
    $blocks = $model->getByCompanyId($companyId);

    // Client tarafında camelCase bekleniyor — snake_case → camelCase dönüşümü
    $formattedBlocks = array_map(function ($row) {
        return [
            'id' => $row['id'],
            'title' => $row['title'],
            'content' => $row['content'],
            'mediaType' => $row['media_type'],
            'mediaUrl' => CdnUrlHelper::signVideoUrlIfNeeded($row['media_url']),
            'year' => ($row['year'] !== null && trim((string)$row['year']) !== '') ? (int)$row['year'] : null,
            'givenBy' => $row['given_by'],
            'order' => (int) $row['order_index']
        ];
    }, $blocks);

    Response::success($formattedBlocks);

} catch (Exception $e) {
    error_log("[HATA] Ödül blokları getirilemedi: " . $e->getMessage());
    Response::error('İçerik yüklenirken bir sorun oluştu.', 500);
}
