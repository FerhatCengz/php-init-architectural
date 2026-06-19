<?php
/**
 * [API: DIŞ KAYNAK ADAY TOPLU GÜNCELLEME]
 * Endpoint: PUT /api/candidates/external-update.php
 * 
 * Amaç: Şirkete ait external adayları toplu olarak günceller.
 * Güvenlik: JWT → company_id ile sahiplik kontrolü
 * 
 * Desteklenen Modlar:
 *   - Tekli: {"id": "...", "first_name": "..."} 
 *   - Toplu: {"candidates": [{"id": "...", "first_name": "..."}, ...]}
 * 
 * Partial Update: Her satırda sadece gönderilen alanlar güncellenir.
 */

require_once __DIR__ . '/../common.php';

// ═══════════════════════════════════════════════════
// 1. AUTH & METHOD
// ═══════════════════════════════════════════════════
$user = AuthMiddleware::authorize(
    ['company'],
    ['admin', 'company_admin', 'recruiter', 'user']
);

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id'];
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);
$input = getJsonInput();

// ═══════════════════════════════════════════════════
// 2. MOD TESPİTİ (Tekli vs Toplu)
// ═══════════════════════════════════════════════════
$candidates = [];

if (!empty($input['candidates']) && is_array($input['candidates'])) {
    // Toplu mod
    $candidates = $input['candidates'];
} elseif (!empty($input['id'])) {
    // Tekli mod → array'e dönüştür (tek API mantığı)
    $candidates = [$input];
} else {
    Response::error('Güncellenecek aday verisi bulunamadı. (id veya candidates[] gerekli)', 422);
}

// ═══════════════════════════════════════════════════
// 3. LİMİT KONTROLÜ
// ═══════════════════════════════════════════════════
$MAX_BULK_UPDATE = 200;
if (count($candidates) > $MAX_BULK_UPDATE) {
    Response::error("Tek seferde en fazla {$MAX_BULK_UPDATE} aday güncellenebilir. Gönderilen: " . count($candidates), 413);
}

// ═══════════════════════════════════════════════════
// 4. VALİDASYON SABİTLERİ
// ═══════════════════════════════════════════════════
$guidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
$allowedFields = [
    'first_name' => ['max' => 100, 'required_not_empty' => true],
    'last_name' => ['max' => 100, 'required_not_empty' => true],
    'email' => ['max' => 255, 'type' => 'email'],
    'phone' => ['max' => 50, 'type' => 'phone'],
    'university' => ['max' => 255],
    'department' => ['max' => 255],
    'grade' => ['max' => 50],
    'gender' => ['enum' => ['Kadın', 'Erkek', 'Belirtmek İstemiyorum']],
    'source_label' => ['max' => 100]
];

// ═══════════════════════════════════════════════════
// 5. SATIR BAZLI VALİDASYON + GÜNCELLEME HAZIRLAMA
// ═══════════════════════════════════════════════════
$db = DbConnection::getInstance()->getConnection();
$stats = ['total' => count($candidates), 'updated' => 0, 'skipped' => 0, 'errors' => []];
$validUpdates = [];

foreach ($candidates as $index => $row) {
    $rowNum = $index + 1;
    $rowErrors = [];

    // ID kontrolü
    $id = isset($row['id']) ? trim($row['id']) : null;
    if (!$id || !preg_match($guidPattern, $id)) {
        $stats['errors'][] = ['row' => $rowNum, 'errors' => ['Geçersiz veya eksik ID.']];
        continue;
    }

    // Alan bazlı validasyon
    $updates = [];
    foreach ($allowedFields as $field => $rules) {
        if (!array_key_exists($field, $row))
            continue;

        $value = $row[$field];

        // Null/boş kontrolü
        if ($value === null || $value === '') {
            if (!empty($rules['required_not_empty'])) {
                $rowErrors[] = "{$field} boş bırakılamaz.";
                continue;
            }
            $updates[$field] = null;
            continue;
        }

        $value = trim($value);

        // Max length
        if (isset($rules['max']) && mb_strlen($value) > $rules['max']) {
            $rowErrors[] = "{$field} en fazla {$rules['max']} karakter olabilir.";
            continue;
        }

        // Email format
        if (isset($rules['type']) && $rules['type'] === 'email') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $rowErrors[] = "Geçersiz e-posta formatı.";
                continue;
            }
            $value = strtolower($value);
        }

        // Phone format
        if (isset($rules['type']) && $rules['type'] === 'phone') {
            $digits = preg_replace('/[^0-9]/', '', $value);
            if (strlen($digits) < 7 || strlen($digits) > 15) {
                $rowErrors[] = "Geçersiz telefon numarası (7-15 rakam).";
                continue;
            }
        }

        // Enum
        if (isset($rules['enum']) && !in_array($value, $rules['enum'], true)) {
            $rowErrors[] = "{$field} değeri geçersiz.";
            continue;
        }

        // XSS Sanitize (email/phone hariç)
        if (!isset($rules['type'])) {
            $value = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }

        $updates[$field] = $value;
    }

    if (!empty($rowErrors)) {
        $stats['errors'][] = ['row' => $rowNum, 'id' => $id, 'errors' => $rowErrors];
        continue;
    }

    if (empty($updates)) {
        $stats['skipped']++;
        continue;
    }

    $validUpdates[] = ['id' => $id, 'updates' => $updates];
}

if (empty($validUpdates)) {
    if (!empty($stats['errors'])) {
        Response::error('Tüm satırlar validasyondan geçemedi.', 422, $stats);
    }
    Response::error('Güncellenecek alan bulunamadı.', 400);
}

// ═══════════════════════════════════════════════════
// 6. TOPLU GÜNCELLEME (Transaction)
// ═══════════════════════════════════════════════════
$startTime = microtime(true);
$db->beginTransaction();

try {
    foreach ($validUpdates as $item) {
        $setClauses = [];
        $params = [':id' => $item['id'], ':cid' => $companyId];

        foreach ($item['updates'] as $field => $value) {
            $paramName = ":{$field}";
            $setClauses[] = "{$field} = {$paramName}";
            $params[$paramName] = $value;
        }

        $sql = "UPDATE external_candidates SET " . implode(', ', $setClauses)
            . " WHERE id = :id AND company_id = :cid";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        if ($stmt->rowCount() > 0) {
            $stats['updated']++;
        } else {
            // Kayıt bulunamadı veya veri aynı
            $stats['skipped']++;
        }
    }

    $db->commit();

    $stats['elapsed_ms'] = round((microtime(true) - $startTime) * 1000);

    Logger::info("[EXTERNAL_BULK_UPDATE] Şirket: {$companyId}, Güncellenen: {$stats['updated']}, Atlanan: {$stats['skipped']}, Hatalı: " . count($stats['errors']));

    Response::success($stats, "Toplu güncelleme tamamlandı.");

} catch (Exception $e) {
    $db->rollBack();
    Logger::error("[KRİTİK_HATA] External bulk update hatası: " . $e->getMessage());
    Response::error('Güncelleme sırasında bir hata oluştu.', 500);
}
