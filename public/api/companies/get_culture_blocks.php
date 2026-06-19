<?php
/**
 * [API: Kültür Blokları Getirme]
 * 
 * Amaç: Belirli bir şirkete ait kültür bloklarını sıralı şekilde döndürür.
 * URL: GET /api/companies/culture_blocks/get.php?company_id={id} VEYA slug üzerinden çalışması planlanabilir.
 * 
 * Güvenlik Notu: Bu veri genellikle anonim kullanıcılara da açık olacak şekilde şirket profilinde sergilenir.
 * Bu nedenle AuthHandler zorunlu değildir, ancak geçerli bir company_id şarttır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CompanyCultureBlock.php';
require_once __DIR__ . '/../../helpers/CdnUrlHelper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $_GET['company_id'] ?? null;

if (!$companyId) {
    Response::error('company_id parametresi zorunludur.', 400);
}

try {
    $model = new CompanyCultureBlock();
    $blocks = $model->getByCompanyId($companyId);

    // Client side tarafında camelCase bekliyor olabiliriz, Mapleme yapalım veya doğrudan iletelim.
    // Tip tanımlamamızda id, title, content, mediaType, mediaUrl, mediaPosition, order var
    $formattedBlocks = array_map(function ($row) {
        return [
            'id' => $row['id'],
            'title' => $row['title'],
            'content' => $row['content'],
            'mediaType' => $row['media_type'],
            'mediaUrl' => CdnUrlHelper::signVideoUrlIfNeeded($row['media_url']),
            'order' => (int) $row['order_index'] // Client'ta order olarak kullanıyoruz
        ];
    }, $blocks);

    Response::success($formattedBlocks);

} catch (Exception $e) {
    // Üst katmana anlamlı ve kontrollü hata dön
    error_log("[HATA] Kültür blokları getirilemedi: " . $e->getMessage());
    Response::error('İçerik yüklenirken bir sorun oluştu.', 500);
}
