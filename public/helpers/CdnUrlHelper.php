<?php
/**
 * [HELPER: CDN URL SANITIZER]
 * Amaç: Dora CDN veya diğer depolama sağlayıcılardan dönen imzalı (signed) URL'leri yönetir.
 * Mimar Notu (SOLID - Single Responsibility): Veritabanına temiz (imzasız) URL kaydetme ve 
 * front-end'e şifreli URL döndürme sorumluluğunu tek noktaya toplar.
 */

require_once __DIR__ . '/EnvLoader.php';
require_once __DIR__ . '/CDNAuthDomain.php';

class CdnUrlHelper
{
    /**
     * URL içerisindeki YOUTHLEARN CDN imza parametrelerini (sign, t, vb.) temizler.
     * Veritabanına saf dosya yolunu kaydetmek için kullanılır.
     * 
     * @param string|null $url
     * @return string|null
     */
    public static function stripSignature(?string $url): ?string
    {
        if (empty($url)) {
            return $url;
        }

        // Sadece YOUTHLEARNcdn içerenleri işlemek istiyorsan buraya if konulabilir, 
        // ama genel geçerli olarak sign ve t yi temizlemek güvenlidir.
        $parsed = parse_url($url);
        if ($parsed === false || !isset($parsed['scheme'], $parsed['host'])) {
            return $url; 
        }

        if (isset($parsed['query'])) {
            parse_str($parsed['query'], $queryParams);
            unset($queryParams['sign']);
            unset($queryParams['t']);
            
            $newQuery = http_build_query($queryParams);
            $cleanUrl = "{$parsed['scheme']}://{$parsed['host']}" . ($parsed['path'] ?? '');
            if (!empty($newQuery)) {
                $cleanUrl .= "?{$newQuery}";
            }
            return $cleanUrl;
        }

        return $url;
    }

    /**
     * Video vb. korunan medya türleri için URL'i (Eğer gerekli yetkilendirme yoksa) imzalar.
     * Halihazırda imzalı ise işlem yapmaz. API response'ları için kullanılır.
     * 
     * @param string|null $url
     * @return string|null
     */
    public static function signVideoUrlIfNeeded(?string $url): ?string
    {
        if (empty($url)) {
            return $url;
        }

        // URL formatı bozuksa veya kendi sunucumuz dışındaysa elleme
        if (strpos($url, 'YOUTHLEARNcdn.doracdn.com') === false) {
            return $url;
        }

        $parsedPath = parse_url($url, PHP_URL_PATH) ?? '';
        $ext = strtolower(pathinfo($parsedPath, PATHINFO_EXTENSION));
        
        // Sadece videoları imzalıyoruz
        if (in_array($ext, ['mp4', 'mov', 'webm'])) {
            // Zaten sign var mı kontrol et
            $query = parse_url($url, PHP_URL_QUERY) ?? '';
            parse_str($query, $queryParams);
            
            if (!isset($queryParams['sign'])) {
                $cdnPrimaryKey = EnvLoader::get('CDN_PRIMARY_KEY', 'ee9906995cb450168aaa7a89a97b5ac3');
                if (!empty($cdnPrimaryKey)) {
                    $authDomain = new CDNAuthDomain($cdnPrimaryKey);
                    return $authDomain->genTypeAUrl($url);
                }
            }
        }

        return $url;
    }
}
