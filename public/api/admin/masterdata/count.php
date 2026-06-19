<?php
/**
 * ============================================================================
 * MASTERDATA ADAY SAYIM PROXY API
 * ============================================================================
 *
 * Endpoint : POST /api/admin/masterdata/count
 * Amaç     : Bulk exclusion (excludeEmails/excludePhones) dahil tüm filtrelerle
 *             MasterData'daki eşleşen benzersiz aday sayısını döner.
 *             GET tabanlı list.php bu filtreleri URL üzerinden taşıyamadığından
 *             bu ayrı POST endpoint'e ihtiyaç duyulur.
 *
 * Request Body:
 *   { "filters": CampaignAudienceFilters }
 *
 * Response:
 *   { "status": "success", "data": { "total": int } }
 *
 * Güvenlik:
 *   - Admin JWT zorunludur (students.read yetkisi).
 *   - MasterData token'ı MasterDataTokenManager üzerinden alınır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../students/_helpers.php';
require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';
require_once __DIR__ . '/../../../services/MasterDataCampaignHelper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('students.read');

$raw     = file_get_contents('php://input');
$input   = json_decode($raw, true);
$filters = (array) ($input['filters'] ?? []);

try {
    $result = callMasterDataFilterApi($filters, 1, 1);
    Response::success(['total' => $result['total']]);
} catch (RuntimeException $e) {
    error_log('[MASTERDATA_COUNT] API hatası: ' . $e->getMessage());
    Response::error('MasterData bağlantı hatası.', 502);
}
