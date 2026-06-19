<?php
/**
 * [MODÜL: GLOBAL SEARCH — DISPATCHER]
 *
 * Amaç: Global aramayı hesap TÜRÜNE göre doğru sağlayıcıya yönlendirir.
 *
 * Mühendislik Notu (SOLID / İzolasyon):
 *   Bu dosya artık SQL içermez; yalnızca yönlendirici (dispatcher) rolündedir (SRP).
 *   Her hesap türünün arama süreci kendi sağlayıcısında izole edilmiştir (DIP):
 *     - company → CompanySearchProvider (ilan + aday + etkinlik)
 *     - club    → ClubSearchProvider    (etkinlik + etkinlik katılımcısı; İLAN YOK)
 *   Yeni bir tür eklemek için sadece SearchProviderFactory'ye case eklenir (OCP).
 *
 * Güvenlik:
 *   - JWT zorunlu (requireAuth)
 *   - Hesap türü JWT'den DEĞİL, company_id ile DB'den canlı çözülür
 *     (AuthMiddleware::resolveCompanyType) → manipüle edilmiş token bypass edemez.
 *   - Şirket bazlı veri izolasyonu her sağlayıcının sorgusunda company_id filtresiyle.
 *   - SQL Injection koruması (prepared statements — sağlayıcılarda).
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId   = $user['context']['company_id'];
$permissions = $user['context']['permissions'] ?? [];
$db          = DbConnection::getInstance()->getConnection();

// ─── Girdi Doğrulama ────────────────────────────────────────────────────────
$query = trim($_GET['q'] ?? '');

if (mb_strlen($query) < 2) {
    Response::success([]);
}

// ─── Türe Göre Sağlayıcı Seçimi (Strategy) ──────────────────────────────────
$type     = AuthMiddleware::resolveCompanyType($companyId); // 'company' | 'club' | ''
$ftQuery  = SearchQueryTokenizer::toBooleanQuery($query);
$provider = SearchProviderFactory::forCompanyType($type, $db, $companyId, $permissions);

// ─── Arama + Birleştirme ────────────────────────────────────────────────────
// Her sağlayıcı kendi alt-bloklarını LIMIT 5 ile çalıştırıp normalize satır döndürür.
// Dispatcher yalnızca birleştirir, tür-içi tutarlı şekilde sıralar ve toplamı keser.
// relevance konvansiyonu: KÜÇÜK = daha alakalı (tüm sağlayıcılar buna uyar).
$rows = $provider->search($query, $ftQuery);

usort($rows, fn(array $a, array $b): int => $a['relevance'] <=> $b['relevance']);
$rows = array_slice($rows, 0, 20);

// ─── Response ───────────────────────────────────────────────────────────────
// url alanı sağlayıcı tarafından üretildiği için ek biçimlendirme gerekmez;
// yalnızca dahili 'relevance' anahtarı dışarı sızdırılmaz.
$formatted = array_map(function (array $row): array {
    return [
        'type'       => $row['type'],
        'id'         => $row['id'],
        'title'      => $row['title'],
        'subtitle'   => $row['subtitle'],
        'meta'       => $row['meta'],
        'url'        => $row['url'],
        'avatar_url' => $row['avatar_url'] ?? null,
    ];
}, $rows);

Response::success($formatted);
