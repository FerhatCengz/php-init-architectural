<?php
/**
 * [MODÜL: SİSTEM ŞABLONLARI]
 * Amaç: Sistemde tanımlı varsayılan pipeline şablon tiplerini ve aşamalarını döndürür.
 * Sihirbazlı "Şablon Oluştur" ekranında kullanılır.
 * 
 * Güvenlik: JWT Kimlik Doğrulaması gereklidir.
 * 
 * API: GET /api/pipeline-templates/system-defaults
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/PipelineSuggestionService.php';

// [1] Kimlik Doğrulama
$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

try {
    $templates = PipelineSuggestionService::getAllSystemTemplates();
    Response::success($templates);
} catch (\Exception $e) {
    error_log("[KRİTİK_HATA] Sistem şablonları yüklenemedi: " . $e->getMessage());
    Response::error('Şablon asistanı geçici olarak hizmet veremiyor.', 500);
}
