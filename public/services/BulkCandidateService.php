<?php
/**
 * [MODÜL: TOPLU ADAY İÇE AKTARMA SERVİSİ]
 * Amaç: Büyük hacimli aday verilerini yüksek performansla veritabanına aktarır.
 * 
 * Mimar Notları:
 * - N+1 sorgu problemi "Batch Fetch + In-Memory Map" stratejisi ile çözüldü.
 * - OR-based sorgu yerine ayrı Email/Phone sorguları kullanılır (Index Scan garantisi).
 * - Race Condition riski Transaction + INSERT IGNORE + doğrulama adımıyla kapatıldı.
 * - PDO parametre limiti (65535) aşılmaması için chunk boyutu kolon sayısına göre dinamik hesaplanır.
 * - company_id ile şirket izolasyonu sağlanır (Multi-tenancy).
 */

// Bağımlılık Notu: Bu servis API katmanından çağrılır (common.php autoloader aktif).
// GuidHelper, DbConnection, Logger sınıfları autoloader tarafından yüklenir.
// Doğrudan çağrılma durumu için güvenlik require'ları:
require_once __DIR__ . '/../helpers/GuidHelper.php';
require_once __DIR__ . '/../db/DbConnection.php';
require_once __DIR__ . '/ScoringService.php';

class BulkCandidateService
{
    private PDO $db;

    // Sabitler: Magic number kullanımını önlemek için
    // company_id eklendi → 13 kolon
    private const EXTERNAL_CANDIDATE_COLUMN_COUNT = 13;
    private const APPLICATION_COLUMN_COUNT = 8; // auto_score eklendi
    private const PDO_MAX_PARAMS = 65535;

    public function __construct()
    {
        $this->db = DbConnection::getInstance()->getConnection();
    }

    /**
     * Toplu aday içe aktarır (Yüksek Performanslı Batch İşlem).
     * 
     * @param string $companyId - İşlemi yapan şirketin ID'si (JWT'den gelir)
     * @param string $jobId - Hedef iş ilanı ID
     * @param string $pipelineId - Hangi aşamaya ekleneceği
     * @param array $candidatesData - Aday listesi [{first_name, last_name, email?, phone?, ...}]
     * @param string $sourceLabel - Kaynak etiketi (Manuel, Excel, LinkedIn vs.)
     * @return array - İşlem istatistikleri {total, success, failed, skipped, errors[]}
     */
    public function importCandidates(string $companyId, string $jobId, string $pipelineId, array $candidatesData, string $sourceLabel = 'Manuel'): array
    {
        $stats = [
            'total' => count($candidatesData),
            'success' => 0,
            'failed' => 0,
            'skipped' => 0,
            'skipped_details' => [],
            'errors' => []
        ];

        if (empty($candidatesData)) {
            return $stats;
        }

        // Scoring Service & Criteria Pre-fetch
        $scoringService = new ScoringService();
        $jobCriteria = $scoringService->getJobCriteria($jobId);

        // Chunk boyutunu PDO parametre limitine göre hesapla
        $chunkSize = (int) floor(self::PDO_MAX_PARAMS / self::EXTERNAL_CANDIDATE_COLUMN_COUNT);
        // Güvenlik marjı: %80 kullan, max 500
        $chunkSize = min(500, (int) ($chunkSize * 0.8));

        $chunks = array_chunk($candidatesData, $chunkSize);

        foreach ($chunks as $chunk) {
            try {
                $this->processChunk($companyId, $jobId, $pipelineId, $chunk, $sourceLabel, $stats, $scoringService, $jobCriteria);
            } catch (\Exception $e) {
                Logger::error("[BULK_IMPORT] Chunk işleme hatası: " . $e->getMessage());
                $stats['failed'] += count($chunk);
                $stats['errors'][] = "Chunk hatası: " . $e->getMessage();
            }
        }

        Logger::info("[BULK_IMPORT] İşlem tamamlandı. Şirket: {$companyId}, Toplam: {$stats['total']}, Başarılı: {$stats['success']}, Atlanan: {$stats['skipped']}, Hatalı: {$stats['failed']}");

        return $stats;
    }

    /**
     * Tek bir chunk'ı Transaction içinde işler.
     * Veri bütünlüğü: Ya hepsi başarılı olur, ya hiçbiri.
     */
    private function processChunk(string $companyId, string $jobId, string $pipelineId, array $chunk, string $sourceLabel, array &$stats, ScoringService $scoringService, array $jobCriteria): void
    {
        // ──────────────────────────────────────────────
        // ADIM 1: Chunk içindeki verileri temizle ve listele
        // ──────────────────────────────────────────────
        $emails = [];
        $phones = [];
        $validItems = [];

        foreach ($chunk as $item) {
            if (empty($item['first_name']) || empty($item['last_name'])) {
                $stats['errors'][] = "Ad/Soyad eksik veri atlandı.";
                $stats['failed']++;
                continue;
            }

            $email = !empty($item['email']) ? trim(strtolower($item['email'])) : null;
            $phone = !empty($item['phone']) ? $this->normalizePhone($item['phone']) : null;

            if ($email)
                $emails[] = $email;
            if ($phone)
                $phones[] = $phone;

            $item['_email'] = $email;
            $item['_phone'] = $phone;

            // Tarih İşleme            // 5. Verileri hazırla
            $timezone = new DateTimeZone('Europe/Istanbul');
            $defaultDate = new DateTime('now', $timezone);
            $appliedDate = $defaultDate->format('Y-m-d H:i:s'); // Default: Şu an (TRT)

            if (!empty($item['applied_date'])) {
                try {
                    // Worker'dan gelen tarih genellikle UTC ISO string'dir (örn: 2026-02-18T11:54:00.000Z)
                    $dt = new DateTime($item['applied_date']);
                    $dt->setTimezone($timezone); // TRT'ye çevir
                    $appliedDate = $dt->format('Y-m-d H:i:s');
                } catch (Exception $e) {
                    // Parse hatası durumunda default (şu an) kullanılır
                }
            }
            $item['_applied_date'] = $appliedDate;

            $validItems[] = $item;
        }

        if (empty($validItems))
            return;

        $emails = array_values(array_unique($emails));
        $phones = array_values(array_unique($phones));

        // ──────────────────────────────────────────────
        // ADIM 2: Mevcut kayıtları toplu çek
        // ──────────────────────────────────────────────
        $existingMap = ['email' => [], 'phone' => []];

        // A. Registered Candidates (global tablo - company filtresi yok)
        $this->fetchByEmail('candidates', 'REGISTERED', $emails, $existingMap);
        $this->fetchByPhone('candidates', 'REGISTERED', $phones, $existingMap);

        // B. External Candidates (ŞİRKETE ÖZEL - company_id filtresi EKLENDİ)
        $this->fetchByEmail('external_candidates', 'EXTERNAL', $emails, $existingMap, $companyId);
        $this->fetchByPhone('external_candidates', 'EXTERNAL', $phones, $existingMap, $companyId);

        // ──────────────────────────────────────────────
        // ADIM 3: Memory'de eşleştirme ve batch listesi oluştur
        // ──────────────────────────────────────────────
        $newExternals = [];
        $potentials = [];

        foreach ($validItems as $item) {
            $email = $item['_email'];
            $phone = $item['_phone'];

            $foundId = null;
            $foundType = null;

            // Öncelik 1: Email eşleşmesi
            if ($email && isset($existingMap['email'][$email])) {
                $foundId = $existingMap['email'][$email]['id'];
                $foundType = $existingMap['email'][$email]['type'];
            }
            // Öncelik 2: Phone eşleşmesi
            elseif ($phone && isset($existingMap['phone'][$phone])) {
                $foundId = $existingMap['phone'][$phone]['id'];
                $foundType = $existingMap['phone'][$phone]['type'];
            }

            // Eşleşme yok → Yeni External Candidate üret
            if (!$foundId) {
                $newId = GuidHelper::generate();
                $foundId = $newId;
                $foundType = 'EXTERNAL';
                $now = date('Y-m-d H:i:s');

                $newExternals[] = [
                    $newId,
                    $companyId, // company_id eklendi
                    $item['first_name'],
                    $item['last_name'],
                    $item['_email'],
                    $item['_phone'],
                    $item['university'] ?? null,
                    $item['department'] ?? null,
                    $item['grade'] ?? null,
                    $item['gender'] ?? 'Belirtmek İstemiyorum',
                    $sourceLabel,
                    $item['_applied_date'], // created_at (Adayın orijinal kayıt tarihi)
                    $defaultDate->format('Y-m-d H:i:s')     // updated_at (Sistem kayıt zamanı - TRT)
                ];

                if ($email)
                    $existingMap['email'][$email] = ['id' => $newId, 'type' => 'EXTERNAL'];
                if ($phone)
                    $existingMap['phone'][$phone] = ['id' => $newId, 'type' => 'EXTERNAL'];
            }

            $potentials[] = [
                'cand_id' => ($foundType === 'REGISTERED') ? $foundId : null,
                'ext_id' => ($foundType === 'EXTERNAL') ? $foundId : null,
                'email' => $item['_email'],
                'phone' => $item['_phone'],
                'name' => $item['first_name'] . ' ' . $item['last_name'],
                'applied_date' => $item['_applied_date'],
                'data' => $item // Scoring için ham veriyi sakla
            ];
        }

        // ──────────────────────────────────────────────
        // ADIM 4: Transaction başlat (Atomik işlem garantisi)
        // ──────────────────────────────────────────────
        $this->db->beginTransaction();

        try {
            // 4a. Batch INSERT: External Candidates
            if (!empty($newExternals)) {
                $this->batchInsertExternalCandidates($newExternals);
            }

            // 4b. Race Condition Koruması
            if (!empty($newExternals)) {
                $insertedExtIds = array_column($newExternals, 0);
                $verifiedIds = $this->verifyExternalCandidatesExist($insertedExtIds);

                foreach ($potentials as $idx => &$p) {
                    if ($p['ext_id'] && in_array($p['ext_id'], $insertedExtIds) && !isset($verifiedIds[$p['ext_id']])) {
                        $realId = $this->findRealExternalId($p['ext_id'], $newExternals, $verifiedIds, $companyId);
                        if ($realId) {
                            $p['ext_id'] = $realId;
                        } else {
                            $stats['failed']++;
                            unset($potentials[$idx]);
                        }
                    }
                }
                unset($p);
            }

            // 4c. Mevcut başvuruları toplu kontrol et
            $existingAppsMap = $this->fetchExistingApplications($jobId, $potentials);

            // 4d. Yeni başvuruları hazırla
            $appsToInsert = [];
            $now = (new DateTime('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');

            foreach ($potentials as $p) {
                if (!$p)
                    continue;

                $key = $p['cand_id'] ? 'c:' . $p['cand_id'] : 'e:' . $p['ext_id'];

                if (isset($existingAppsMap[$key])) {
                    $stats['skipped']++;
                    $stats['skipped_details'][] = [
                        'name' => $p['name'],
                        'email' => $p['email'],
                        'phone' => $p['phone'],
                        'reason' => 'Bu ilana zaten başvurmuş.'
                    ];
                    continue;
                }

                // Auto Score Hesaplama
                $score = 0;

                if ($p['cand_id']) {
                    // Registered Candidate: ID ile hesapla (string UUID)
                    $score = $scoringService->calculateScore($jobId, $p['cand_id']);
                } else {
                    // External Candidate: Array verisiyle hesapla
                    $candidateData = $p['data'] ?? [];
                    if (!empty($candidateData)) {
                        $score = $scoringService->calculateScoreFromData($jobId, $candidateData, $jobCriteria);
                    }
                }

                $appsToInsert[] = [
                    GuidHelper::generate(),
                    $jobId,
                    $pipelineId,
                    $p['cand_id'],
                    $p['ext_id'],
                    $score, // auto_score
                    $p['applied_date'], // created_at (Adayın başvuru tarihi)
                    $now  // updated_at (Sistem kayıt zamanı - TRT)
                ];
                $stats['success']++;
                $existingAppsMap[$key] = true;
            }

            // 4e. Batch INSERT: Applications
            if (!empty($appsToInsert)) {
                $this->batchInsertApplications($appsToInsert);
            }

            $this->db->commit();

        } catch (\Exception $e) {
            $this->db->rollBack();
            Logger::error("[KRİTİK_HATA] Bulk import chunk transaction başarısız: " . $e->getMessage());
            throw $e;
        }
    }

    // ═══════════════════════════════════════════════
    // FETCH METOTLARI (Index-Optimized, Ayrı Sorgular)
    // ═══════════════════════════════════════════════

    /**
     * Email'e göre mevcut kayıtları çeker.
     * @param string|null $companyId - external_candidates tablosu için şirket filtresi
     */
    private function fetchByEmail(string $table, string $type, array $emails, array &$map, ?string $companyId = null): void
    {
        if (empty($emails))
            return;

        $placeholders = implode(',', array_fill(0, count($emails), '?'));
        $params = array_values($emails);

        // external_candidates → şirket filtresi EKLENDİ
        $companyCondition = "";
        if ($companyId && $table === 'external_candidates') {
            $companyCondition = " AND company_id = ? ";
            $params[] = $companyId;
        }

        $sql = "SELECT id, email, phone FROM {$table} WHERE email IN ({$placeholders}) {$companyCondition}";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($row['email']) {
                $map['email'][$row['email']] = ['id' => $row['id'], 'type' => $type];
            }
            if ($row['phone']) {
                $map['phone'][$row['phone']] = ['id' => $row['id'], 'type' => $type];
            }
        }
    }

    /**
     * Phone'a göre mevcut kayıtları çeker.
     * @param string|null $companyId - external_candidates tablosu için şirket filtresi
     */
    private function fetchByPhone(string $table, string $type, array $phones, array &$map, ?string $companyId = null): void
    {
        if (empty($phones))
            return;

        $phonesToQuery = [];
        foreach ($phones as $p) {
            if (!isset($map['phone'][$p])) {
                $phonesToQuery[] = $p;
            }
        }

        if (empty($phonesToQuery))
            return;

        $placeholders = implode(',', array_fill(0, count($phonesToQuery), '?'));
        $params = array_values($phonesToQuery);

        // external_candidates → şirket filtresi EKLENDİ
        $companyCondition = "";
        if ($companyId && $table === 'external_candidates') {
            $companyCondition = " AND company_id = ? ";
            $params[] = $companyId;
        }

        $sql = "SELECT id, email, phone FROM {$table} WHERE phone IN ({$placeholders}) {$companyCondition}";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($row['phone']) {
                $map['phone'][$row['phone']] = ['id' => $row['id'], 'type' => $type];
            }
            if ($row['email']) {
                $map['email'][$row['email']] = ['id' => $row['id'], 'type' => $type];
            }
        }
    }

    // ═══════════════════════════════════════════════
    // BATCH INSERT METOTLARI
    // ═══════════════════════════════════════════════

    private function batchInsertExternalCandidates(array $rows): void
    {
        if (empty($rows))
            return;

        $placeholders = [];
        $values = [];
        $colCount = self::EXTERNAL_CANDIDATE_COLUMN_COUNT;

        foreach ($rows as $row) {
            $placeholders[] = '(' . implode(',', array_fill(0, $colCount, '?')) . ')';
            foreach ($row as $val) {
                $values[] = $val;
            }
        }

        // company_id eklendi
        $sql = "INSERT IGNORE INTO external_candidates "
            . "(id, company_id, first_name, last_name, email, phone, university, department, grade, gender, source_label, created_at, updated_at) "
            . "VALUES " . implode(',', $placeholders);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
    }

    private function batchInsertApplications(array $rows): void
    {
        if (empty($rows))
            return;

        $placeholders = [];
        $values = [];
        $colCount = self::APPLICATION_COLUMN_COUNT;

        foreach ($rows as $row) {
            $placeholders[] = '(' . implode(',', array_fill(0, $colCount, '?')) . ')';
            foreach ($row as $val) {
                $values[] = $val;
            }
        }

        $sql = "INSERT INTO applications "
            . "(id, job_id, pipeline_id, candidate_id, external_candidate_id, auto_score, created_at, updated_at) "
            . "VALUES " . implode(',', $placeholders);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
    }

    // ═══════════════════════════════════════════════
    // DOĞRULAMA VE YARDIMCI METOTLAR
    // ═══════════════════════════════════════════════

    private function verifyExternalCandidatesExist(array $ids): array
    {
        if (empty($ids))
            return [];

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT id FROM external_candidates WHERE id IN ({$placeholders})";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_values($ids));

        $verified = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $verified[$row['id']] = true;
        }
        return $verified;
    }

    /**
     * INSERT IGNORE ile atlanmış bir kaydın gerçek ID'sini bulur.
     * Şirket filtresi ekli — başka şirketin kaydına erişim engellenir.
     */
    private function findRealExternalId(string $failedId, array $newExternals, array $verifiedIds, ?string $companyId = null): ?string
    {
        foreach ($newExternals as $row) {
            if ($row[0] === $failedId) {
                // İndeks kaydırması: company_id eklendi, indeksler değişti
                // Eski: 0:id, 1:company, 2:first, 3:last, 4:email, 5:phone
                // Yeni: 0:id, 1:companyId, 2:first, 3:last, 4:email, 5:phone
                $email = $row[4];
                $phone = $row[5];

                if ($email) {
                    // company_id kontrolü eklendi (eğer varsa)
                    $sql = "SELECT id FROM external_candidates WHERE email = ?";
                    $params = [$email];

                    if ($companyId) {
                        $sql .= " AND company_id = ?";
                        $params[] = $companyId;
                    }
                    $sql .= " LIMIT 1";

                    $stmt = $this->db->prepare($sql);
                    $stmt->execute($params);
                    $result = $stmt->fetchColumn();
                    if ($result)
                        return $result;
                }

                if ($phone) {
                    $sql = "SELECT id FROM external_candidates WHERE phone = ?";
                    $params = [$phone];

                    if ($companyId) {
                        $sql .= " AND company_id = ?";
                        $params[] = $companyId;
                    }
                    $sql .= " LIMIT 1";

                    $stmt = $this->db->prepare($sql);
                    $stmt->execute($params);
                    $result = $stmt->fetchColumn();
                    if ($result)
                        return $result;
                }
                break;
            }
        }
        return null;
    }

    private function fetchExistingApplications(string $jobId, array $potentials): array
    {
        $candIds = [];
        $extIds = [];

        foreach ($potentials as $p) {
            if (!$p)
                continue;
            if ($p['cand_id'])
                $candIds[$p['cand_id']] = true;
            if ($p['ext_id'])
                $extIds[$p['ext_id']] = true;
        }

        $candIds = array_keys($candIds);
        $extIds = array_keys($extIds);

        if (empty($candIds) && empty($extIds))
            return [];

        $map = [];

        if (!empty($candIds)) {
            $placeholders = implode(',', array_fill(0, count($candIds), '?'));
            $sql = "SELECT candidate_id FROM applications WHERE job_id = ? AND candidate_id IN ({$placeholders})";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(array_merge([$jobId], $candIds));

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map['c:' . $row['candidate_id']] = true;
            }
        }

        if (!empty($extIds)) {
            $placeholders = implode(',', array_fill(0, count($extIds), '?'));
            $sql = "SELECT external_candidate_id FROM applications WHERE job_id = ? AND external_candidate_id IN ({$placeholders})";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(array_merge([$jobId], $extIds));

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map['e:' . $row['external_candidate_id']] = true;
            }
        }

        return $map;
    }

    /**
     * Telefon numarasını normalize eder.
     */
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);

        if (strlen($digits) === 12 && str_starts_with($digits, '90')) {
            return '0' . substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '5')) {
            return '0' . $digits;
        }

        return $digits;
    }
}

