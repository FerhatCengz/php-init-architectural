<?php 
/**
 * [HELPER: CDN AUTH DOMAIN]
 * Amaç: Dora CDN için güvenli (imzalı) URL üretir.
 * Mimar Notu: Video vb. medya dosyalarının yetkisiz izlenmesini engellemek için kullanılır.
 */

date_default_timezone_set('Europe/Istanbul');

class CDNAuthDomain
{
    private $primaryKey;
    private $signName;
    private $timeName;
    private $uid;
    private $ts;

    public function __construct($primaryKey, $signName = 'sign', $timeName = 't', $uid = 0, $ts = null)
    {
        $this->primaryKey = $primaryKey;
        $this->signName = $signName;
        $this->timeName = $timeName;
        $this->uid = $uid;
        // Varsayılan geçerlilik süresi: şu andan itibaren 2 saat (7200 saniye)
        $this->ts = $ts ?: (time() + 7200);
    }

    private function getRandomString($length = 10)
    {
        return substr(str_shuffle(str_repeat(
            $x = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ',
            ceil($length / strlen($x))
        )), 1, $length);
    }

    public function genTypeAUrl($url)
    {
        $rand = $this->getRandomString();
        $arr = parse_url($url);
        
        // Eğer port varsa host'a eklenmeli, fakat CDN URL'lerinde standart olduğu için path'i alıyoruz.
        $path = $arr["path"] ?? "";
        
        $text = $path . "-" . $this->ts . "-" . $rand . "-" . $this->uid . "-" . $this->primaryKey;
        $hash = md5($text);
        
        $authArg = "{$this->signName}={$this->ts}-{$rand}-{$this->uid}-{$hash}";
        
        $scheme = $arr["scheme"] ?? "https";
        $host = $arr["host"] ?? "";
        
        $result = "{$scheme}://{$host}{$path}";
        if (array_key_exists("query", $arr) && !empty($arr["query"])) {
            $result = $result . "?{$arr["query"]}&{$authArg}";
        } else {
            $result = $result . "?{$authArg}";
        }
        return $result;
    }

    public function genTypeBUrl($url)
    {
        $arr = parse_url($url);
        $tnow = date('YmdHi', $this->ts);
        $path = $arr["path"] ?? '';
        $text = "{$this->primaryKey}{$tnow}{$path}";
        $hash = md5($text);
        
        $scheme = $arr["scheme"] ?? "https";
        $host = $arr["host"] ?? "";
        
        $result = "{$scheme}://{$host}/{$tnow}/{$hash}{$path}";
        if (array_key_exists("query", $arr) && !empty($arr["query"])) {
            $result = $result . "?{$arr["query"]}";
        }
        return $result;
    }

    public function genTypeCUrl($url)
    {
        $ts = dechex($this->ts);
        $arr = parse_url($url);
        $path = $arr["path"] ?? '';
        $text = "{$this->primaryKey}{$path}{$ts}";
        $hash = md5($text);
        
        $scheme = $arr["scheme"] ?? "https";
        $host = $arr["host"] ?? "";
        
        $result = "{$scheme}://{$host}/{$hash}/{$ts}{$path}";
        if (array_key_exists("query", $arr) && !empty($arr["query"])) {
            $result = $result . "?{$arr["query"]}";
        }
        return $result;
    }

    public function genTypeDUrl($url, $ts_base = 10)
    {
        $arr = parse_url($url);
        $ts_str = (string)$this->ts;
        if ($ts_base == 16) {
            $ts_str = dechex($this->ts);
        }
        
        $path = $arr["path"] ?? '';
        $text = "{$this->primaryKey}{$path}{$ts_str}";
        $hash = md5($text);
        $authArg = "{$this->signName}={$hash}&{$this->timeName}={$ts_str}";
        
        $scheme = $arr["scheme"] ?? "https";
        $host = $arr["host"] ?? "";
        
        $result = "{$scheme}://{$host}{$path}";
        if (array_key_exists("query", $arr) && !empty($arr["query"])) {
            $result = $result . "?{$arr["query"]}&{$authArg}";
        } else {
            $result = $result . "?{$authArg}";
        }
        return $result;
    }

    public function genTypeEUrl($url, $ts_base = 10)
    {
        $arr = parse_url($url);
        $ts_str = (string)$this->ts;
        if ($ts_base == 16) {
            $ts_str = dechex($this->ts);
        }
        
        $host = $arr["host"] ?? '';
        $path = $arr["path"] ?? '';
        
        $text = "{$this->primaryKey}{$host}{$path}{$this->ts}";
        $hash = md5($text);
        
        $authArg = "{$this->signName}={$hash}&{$this->timeName}={$this->ts}";
        
        $scheme = $arr["scheme"] ?? "https";
        
        $result = "{$scheme}://{$host}{$path}";
        if (array_key_exists("query", $arr) && !empty($arr["query"])) {
            $result = $result . "?{$arr["query"]}&{$authArg}";
        } else {
            $result = $result . "?{$authArg}";
        }
        return $result;
    }
}
