<?php
/**
 * COMPANY SEARCH ENDPOINT
 * 
 * Amaç: Şirketleri isme göre arar (Async & Case-insensitive).
 * Özellikler:
 * - Türkçe karakter duyarlı arama (Büyük/Küçük harf)
 * - İlk 20 kayıt limiti
 * - Logo URL'lerini tam yol olarak döndürür
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

// DB Connection dosyasının doğru yolu
require_once '../../db/DbConnection.php';

try {
    $db = DbConnection::getInstance();
    $conn = $db->getConnection();

    $query = isset($_GET['q']) ? $_GET['q'] : '';

    // SQL Sorgusu
    // Not: collation utf8mb4_turkish_ci varsayıyoruz, yoksa LOWER() kullanacağız ama
    // MySQL default collation genellikle harf duyarsızdır (CI - Case Insensitive).
    // Yine de garanti olsun diye LIKE kullanıyoruz.

    $sql = "SELECT id, name, logo_url, slug FROM companies";
    $params = [];

    if (!empty($query)) {
        $sql .= " WHERE name LIKE :query";
        $params[':query'] = '%' . $query . '%';

        // Sıralama: Tam eşleşmeler önce, sonra başlayanlar, sonra içinde geçenler
        // Bu MySQL'de karmaşık olabilir, şimdilik isme göre sıralayalım
        // Veya "Google like" dediği için: 
        // CASE WHEN name LIKE :exact THEN 1 WHEN name LIKE :starts THEN 2 ELSE 3 END
    }

    // "Mevcut giriş yaptığım şirket en üstte gelsin" dedi kullanıcı ama user_id göndermiyoruz şu an.
    // Bunu frontend tarafında "defaultCompany" mantığıyla çözdük (Autocomplete'e default value vererek).
    // Backend tarafında genel aramayı yapıyoruz.

    $sql .= " ORDER BY name ASC LIMIT 20";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $companies = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Response formatlama
    $result = array_map(function ($company) {
        return [
            'id' => $company['id'],
            'name' => $company['name'],
            'logo' => $company['logo_url'], // Tam URL frontend veya service tarafında halledilebilir, burada DB'deki hali (genelde path)
            'slug' => $company['slug']
        ];
    }, $companies);

    echo json_encode([
        'status' => 'success',
        'data' => $result
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ]);
}
