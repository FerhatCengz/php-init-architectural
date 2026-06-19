<?php
require_once __DIR__ . '/../common.php';

/**
 * [STATİK REFERANS VERİSİ: ÜNİVERSİTELER]
 *
 * Kaynak: ref_universities tablosu (artık hardcoded dizi DEĞİL — normalize edildi).
 *
 * Yanıt sözleşmesi (geriye uyumlu):
 *   [{ "id": <int>, "value": <ad> }]
 *   - `value` = üniversite adı → mevcut metin-bazlı tüketiciler (öğrenci filtreleri,
 *     aday formları) bozulmadan çalışır.
 *   - `id`    = ref_universities.id → kulüp formu gibi FK gerektiren yerler kullanır.
 */

$db = DbConnection::getInstance()->getConnection();

$stmt = $db->query("SELECT id, name FROM ref_universities WHERE is_active = 1 ORDER BY name ASC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$universities = array_map(static function (array $r): array {
    return [
        'id' => (int) $r['id'],
        'value' => $r['name'],
    ];
}, $rows);

Response::success($universities);
