<?php
// helpers/EnvLoader.php

class EnvLoader
{
    private static $loaded = false;
    private static $vars = [];

    /**
     * .env dosyasını yükler ve değişkenleri parse eder.
     * @param string $path .env dosyasının tam yolu
     */
    public static function load($path = null)
    {
        if (self::$loaded)
            return;

        if ($path === null) {
            $path = __DIR__ . '/../.env';
        }

        if (!file_exists($path)) {
            error_log("[EnvLoader] .env dosyası bulunamadı: $path");
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            // Yorum satırlarını atla
            if (strpos(trim($line), '#') === 0)
                continue;

            // KEY=VALUE ayrıştır
            if (strpos($line, '=') !== false) {
                list($key, $value) = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                // Tırnak işaretlerini temizle
                $value = trim($value, '"\'');

                self::$vars[$key] = $value;

                // Aynı zamanda $_ENV ve putenv ile de erişilebilir olsun
                $_ENV[$key] = $value;
                putenv("$key=$value");
            }
        }

        self::$loaded = true;
    }

    /**
     * Ortam değişkenini döndürür.
     * @param string $key Değişken adı
     * @param mixed $default Varsayılan değer
     * @return mixed
     */
    public static function get($key, $default = null)
    {
        if (!self::$loaded) {
            self::load();
        }
        return self::$vars[$key] ?? $default;
    }
}
