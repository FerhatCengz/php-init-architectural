<?php
// db/DbConnection.php

require_once __DIR__ . '/../helpers/EnvLoader.php';

class DbConnection
{
    private static $instance = null;
    private $conn;

    /**
     * DbConnection yapıcı metodu.
     * .env dosyasından veritabanı bilgilerini okur ve bağlantı kurar.
     */
    private function __construct()
    {
        EnvLoader::load();

        $host = EnvLoader::get('DB_HOST', 'localhost');
        $db_name = EnvLoader::get('DB_NAME', 'YOUTHLEARN_ats');
        $username = EnvLoader::get('DB_USER', 'root');
        $password = EnvLoader::get('DB_PASS', '');

        $this->conn = null;
        try {
            $this->conn = new PDO(
                "mysql:host={$host};dbname={$db_name}",
                $username,
                $password,
                array(
                    PDO::ATTR_PERSISTENT => false,
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    
                    // --- GLOBAL TİP DÜZELTMESİ (AŞAĞIDAKİ İKİ SATIR EKLENECEK) ---
                    PDO::ATTR_EMULATE_PREPARES => false,   // MySQL'in native veri tiplerini kullanmasını sağlar
                    PDO::ATTR_STRINGIFY_FETCHES => false   // Rakamları string'e dönüştürmeyi kapatır
                    // -------------------------------------------------------------
                )
            );
            $this->conn->exec("SET NAMES 'utf8mb4'");
            $this->conn->exec("SET CHARACTER SET utf8mb4");
            $this->conn->exec("SET COLLATION_CONNECTION = 'utf8mb4_unicode_ci'");
        } catch (PDOException $exception) {
            error_log("[DbConnection] Bağlantı Hatası: " . $exception->getMessage());
            throw new Exception("Veritabanı bağlantı hatası oluştu.");
        }
    }

    /**
     * Singleton örneği döndürür.
     * @return DbConnection
     */
    public static function getInstance()
    {
        if (self::$instance == null) {
            self::$instance = new DbConnection();
        }
        return self::$instance;
    }

    /**
     * PDO bağlantısını döndürür.
     * @return PDO|null
     */
    public function getConnection()
    {
        return $this->conn;
    }

    /**
     * Veritabanı bağlantısını kapatır.
     */
    public function closeConnection()
    {
        $this->conn = null;
    }
}
