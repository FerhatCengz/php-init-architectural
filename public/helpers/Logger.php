<?php
// helpers/Logger.php

class Logger
{
    private static $logDir = __DIR__ . '/../logs'; // public/logs

    public static function init()
    {
        if (!is_dir(self::$logDir)) {
            mkdir(self::$logDir, 0777, true);
        }
    }

    /**
     * Bilgilendirme logu yazar.
     */
    public static function info($message, $context = [])
    {
        self::log('INFO', $message, $context);
    }

    /**
     * Hata logu yazar.
     */
    public static function error($message, $context = [])
    {
        self::log('ERROR', $message, $context);
    }

    /**
     * Uyarı logu yazar.
     */
    public static function warn($message, $context = [])
    {
        self::log('WARNING', $message, $context);
    }

    /**
     * Debug logu yazar (Geliştirme aşaması için).
     */
    public static function debug($message, $context = [])
    {
        self::log('DEBUG', $message, $context);
    }

    /**
     * Log kaydını dosyaya işler.
     */
    private static function log($level, $message, $context = [])
    {
        self::init();

        $date = date('Y-m-d');
        $time = date('H:i:s');
        $file = self::$logDir . "/app-{$date}.log";

        // Context verisini JSON string'e çevir
        $contextString = !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';

        // Log formatı: [SAAT] [LEVEL] MESAJ {CONTEXT}
        $logLine = "[{$time}] [{$level}] {$message} {$contextString}" . PHP_EOL;

        // Dosyaya ekle
        file_put_contents($file, $logLine, FILE_APPEND);
    }
}
