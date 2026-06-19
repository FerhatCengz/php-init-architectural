<?php
// models/AdvancedBaseModel.php

require_once __DIR__ . '/../db/DbConnection.php';
require_once __DIR__ . '/../services/CacheService.php';

class AdvancedBaseModel
{
    protected $entity_conn;
    protected $table;
    protected $primaryKey = "id";
    protected $cache;

    public function __construct($db = null, $table = null, $primaryKey = "id")
    {
        if ($db === null) {
            $this->entity_conn = DbConnection::getInstance()->getConnection();
        } else {
            $this->entity_conn = $db;
        }
        $this->table = $table;
        $this->primaryKey = $primaryKey;
        $this->cache = CacheService::getInstance();
    }

    /**
     * Sınıf içerisindeki PDO veritabanı bağlantı nesnesini dışarıya açar.
     * Transaction başlatma/bitirme işlemleri için kullanılır.
     * 
     * @return PDO
     */
    public function getConnection(): PDO
    {
        return $this->entity_conn;
    }

    /**
     * Otomatik SQL oluşturarak sayfalama yapar.
     * @param array $opts ['filters'=>['col'=>'val'], 'q'=>'search', 'search_columns'=>['col1'], ...]
     */
    public function paginate(array $opts = []): array
    {
        $sql = "SELECT * FROM {$this->table}";
        $params = [];
        $where = [];

        // 1. Filtreler (Exact Match)
        if (!empty($opts['filters']) && is_array($opts['filters'])) {
            foreach ($opts['filters'] as $col => $val) {
                // Güvenlik: Kolon adı kontrolü (sadece harf, rakam, _)
                if (preg_match('/^[a-zA-Z0-9_]+$/', $col)) {
                    $where[] = "$col = :filter_$col";
                    $params[":filter_$col"] = $val;
                }
            }
        }

        // 2. Arama (LIKE)
        if (!empty($opts['q']) && !empty($opts['search_columns']) && is_array($opts['search_columns'])) {
            $likes = [];
            $term = '%' . $opts['q'] . '%';
            $searchIndex = 0;
            foreach ($opts['search_columns'] as $col) {
                if (preg_match('/^[a-zA-Z0-9_]+$/', $col)) {
                    $searchKey = ":search_q_{$searchIndex}";
                    $likes[] = "$col LIKE {$searchKey}";
                    $params[$searchKey] = $term;
                    $searchIndex++;
                }
            }
            if (!empty($likes)) {
                $where[] = '(' . implode(' OR ', $likes) . ')';
            }
        }

        if (!empty($where)) {
            $sql .= " WHERE " . implode(' AND ', $where);
        }

        return $this->paginationExecuteSQL($sql, $params, $opts);
    }

    /**
     * Kendi SQL sorgunuzu (JOIN dahil) verin, pagetion ve meta bilgileri ekler.
     * @param string $baseSql SELECT ... FROM ... WHERE ... (ORDER, LIMIT, OFFSET hariç)
     * @param array $params PDO parametreleri
     * @param array $opts [
     *   'limit' => 20,
     *   'offset' => 0,
     *   'order_by' => 'id',
     *   'order_dir' => 'DESC',
     *   'cache_ttl' => 60 // Opsiyonel cache süresi
     * ]
     * @return array ['data'=>[], 'meta'=>['total'=>int,'limit'=>int,'offset'=>int,...]]
     */
    public function paginationExecuteSQL(string $baseSql, array $params = [], array $opts = []): array
    {
        // Cache Key Oluşturma (Eğer cache_ttl varsa)
        if (isset($opts['cache_ttl']) && $opts['cache_ttl'] > 0) {
            $cacheKey = "sql:" . md5($baseSql . serialize($params) . serialize($opts));
            $cached = $this->cache->get($cacheKey);
            if ($cached) {
                return $cached; // Cache hit!
            }
        }

        $limit = isset($opts['limit']) ? max(0, (int) $opts['limit']) : 20;
        $offset = isset($opts['offset']) ? max(0, (int) $opts['offset']) : 0;
        $orderBy = $opts['order_by'] ?? $this->primaryKey;
        $orderDir = strtoupper($opts['order_dir'] ?? 'DESC');

        // ORDER BY güvenliği (Çoklu sıralama desteği eklendi: virgül, boşluk, ASC/DESC)
        if (!preg_match('/^[a-zA-Z0-9_\.\, ]+$/', $orderBy)) {
            $orderBy = $this->primaryKey;
        }
        $orderDir = in_array($orderDir, ['ASC', 'DESC'], true) ? $orderDir : 'DESC';

        // Toplam kayıt sayısı için COUNT(*)
        // Alt sorgu kullanarak karmaşık querylerde de doğru çalışmasını sağla
        $countSql = "SELECT COUNT(*) FROM (" . $baseSql . ") AS sub";
        $countStmt = $this->entity_conn->prepare($countSql);
        foreach ($params as $k => $v)
            $countStmt->bindValue($k, $v);
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        // Veri sorgusu
        $sql = $baseSql . " ORDER BY $orderBy $orderDir";
        if ($limit > 0)
            $sql .= " LIMIT :limit OFFSET :offset";
        $stmt = $this->entity_conn->prepare($sql);
        foreach ($params as $k => $v)
            $stmt->bindValue($k, $v);
        if ($limit > 0) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Meta
        $pageSize = $limit > 0 ? $limit : $total;
        $page = $limit > 0 ? (int) floor($offset / $limit) + 1 : 1;
        $totalPages = $limit > 0 ? (int) ceil($total / $limit) : 1;

        $result = [
            'data' => $rows,
            'meta' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'page' => $page,
                'pageSize' => $pageSize,
                'totalCount' => $total,
                'totalPages' => $totalPages,
            ],
        ];

        // Cache'e yaz
        if (isset($opts['cache_ttl']) && $opts['cache_ttl'] > 0) {
            $this->cache->set($cacheKey, $result, $opts['cache_ttl']);
        }

        return $result;
    }

    /** Güvenli parametre bağlama */
    private function bindSafe(PDOStatement $stmt, string $param, $value): void
    {
        if (is_null($value)) {
            $stmt->bindValue($param, null, PDO::PARAM_NULL);
            return;
        }
        if (is_int($value)) {
            $stmt->bindValue($param, $value, PDO::PARAM_INT);
            return;
        }
        if (is_bool($value)) {
            $stmt->bindValue($param, $value ? 1 : 0, PDO::PARAM_INT);
            return;
        }
        if (is_float($value)) {
            $stmt->bindValue($param, $value);
            return;
        }
        // XSS Önlemi: HTML entity'lerini temizle
        // FIX: JSON verileri bozduğu için kaldırıldı. XSS önlemi çıktı (output) aşamasında alınmalı.
        // PDO zaten SQL Injection'ı önler.
        $stmt->bindValue($param, $value);
    }

    public function entity_create($data)
    {
        // UUID oluşturma (MySQL 8+ built-in fonksiyonu yoksa PHP'de üretilmeli, burada DB'ye bırakıyoruz veya trigger ile)
        // Ancak bizim şemada IDler CHAR(36), bu yüzden eğer ID gelmemişse PHP tarafında üretmek lazım.
        if (!isset($data['id'])) {
            $data['id'] = $this->generateUUID();
        }

        $columns = implode(", ", array_keys($data));
        $placeholders = ":" . implode(", :", array_keys($data));
        $query = "INSERT INTO {$this->table} ({$columns}) VALUES ({$placeholders})";
        $stmt = $this->entity_conn->prepare($query);

        foreach ($data as $key => $value) {
            $this->bindSafe($stmt, ":{$key}", $value);
        }

        if ($stmt->execute()) {
            $this->cache->clearPattern("{$this->table}:*"); // İlgili tablo cache'ini temizle
            return $data['id']; // UUID dön
        }
        return false;
    }

    public function entity_update($id, $data)
    {
        $setClause = implode(", ", array_map(fn($k) => "{$k}=:{$k}", array_keys($data)));
        $query = "UPDATE {$this->table} SET {$setClause} WHERE {$this->primaryKey}=:id";
        $stmt = $this->entity_conn->prepare($query);

        $this->bindSafe($stmt, ":id", $id);

        foreach ($data as $key => $value) {
            $this->bindSafe($stmt, ":{$key}", $value);
        }

        $result = $stmt->execute();
        if ($result) {
            $this->cache->delete("{$this->table}:{$id}");
            $this->cache->clearPattern("{$this->table}:list:*");
        }
        return $result;
    }

    public function entity_delete($id)
    {
        $query = "DELETE FROM {$this->table} WHERE {$this->primaryKey}=:id";
        $stmt = $this->entity_conn->prepare($query);
        $this->bindSafe($stmt, ':id', $id);

        $result = $stmt->execute();
        if ($result) {
            $this->cache->delete("{$this->table}:{$id}");
            $this->cache->clearPattern("{$this->table}:list:*");
        }
        return $result;
    }

    public function entity_readAll()
    {
        $cacheKey = "{$this->table}:list:all";
        $cached = $this->cache->get($cacheKey);
        if ($cached)
            return $cached;

        $stmt = $this->entity_conn->prepare("SELECT * FROM {$this->table} ORDER BY {$this->primaryKey} DESC");
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->cache->set($cacheKey, $data, 300); // 5 dk cache
        return $data;
    }

    public function entity_readById($id)
    {
        $cacheKey = "{$this->table}:{$id}";
        $cached = $this->cache->get($cacheKey);
        if ($cached)
            return $cached;

        $stmt = $this->entity_conn->prepare("SELECT * FROM {$this->table} WHERE {$this->primaryKey}=:id");
        $this->bindSafe($stmt, ':id', $id);
        $stmt->execute();
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($data) {
            $this->cache->set($cacheKey, $data, 3600); // 1 saat cache
        }
        return $data;
    }

    protected function generateUUID()
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff)
        );
    }
}
