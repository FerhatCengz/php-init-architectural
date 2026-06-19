<?php

require_once __DIR__ . '/ConfigCipher.php';
require_once __DIR__ . '/SenderAccount.php';
require_once __DIR__ . '/SenderHeader.php';

/**
 * [REPOSITORY: SENDER ACCOUNT]
 *
 * Amaç: sender_accounts ve sender_headers tablolarını okur, satırları
 * tipli value object'lere çevirir, config_json'u ConfigCipher ile çözer.
 *
 * @solid
 *   SRP : Yalnızca DB okuma + decrypt. Hesap oluşturma/güncelleme bu sınıfta DEĞİL
 *         (Faz 2 admin CRUD endpoint'lerinde olacak).
 *   DIP : Driver/Manager katmanı bu sınıfa bağımlıdır, doğrudan PDO'ya değil.
 *
 * Performans:
 *   - In-memory cache (request scope): aynı request içinde aynı ID iki kez sorgulanırsa
 *     ikinci sefer DB'ye gitmez (decrypt maliyeti de tekrar ödenmez).
 *   - findActiveByChannel() ve listHeadersByAccount() listeleme metodları
 *     küçük veri kümesi olduğu için ayrıca cache'lenmez (DB index ile yeterince hızlı).
 */
final class SenderAccountRepository
{
    private PDO $db;

    /** @var array<int, SenderAccount> ID → SenderAccount; request-scope cache */
    private array $accountCache = [];

    /** @var array<int, SenderHeader> ID → SenderHeader; request-scope cache */
    private array $headerCache = [];

    public function __construct(?PDO $db = null)
    {
        // Constructor injection (DIP) — testlerde mock PDO geçirilebilir.
        $this->db = $db ?? DbConnection::getInstance()->getConnection();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HESAP OKUMA
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Verilen ID'deki hesabı döndürür. config_json decrypt edilmiş halde gelir.
     *
     * @throws RuntimeException Hesap bulunamazsa veya decrypt başarısız olursa
     */
    public function findById(int $id): SenderAccount
    {
        // Request-scope cache: aynı hesap birden fazla yerden çağrılırsa decrypt tekrarlanmaz.
        if (isset($this->accountCache[$id])) {
            return $this->accountCache[$id];
        }

        $stmt = $this->db->prepare(
            'SELECT id, provider_key, channel, label, slug, config_json, is_active, is_default
             FROM sender_accounts
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException("[SENDER_ACCOUNT] ID #{$id} bulunamadı.");
        }

        return $this->accountCache[$id] = $this->hydrateAccount($row);
    }

    /**
     * Belirli kanaldaki AKTİF hesapları döndürür (UI listesi için).
     * config_json yine decrypt edilir; ancak listeleme endpoint'i bu
     * alanı kullanıcıya SUNMAZ (mask edilir).
     *
     * @return SenderAccount[]
     */
    public function findActiveByChannel(string $channel): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, provider_key, channel, label, slug, config_json, is_active, is_default
             FROM sender_accounts
             WHERE channel = :ch AND is_active = 1
             ORDER BY is_default DESC, label ASC'
        );
        $stmt->bindValue(':ch', $channel);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $accounts = [];
        foreach ($rows as $row) {
            $account = $this->hydrateAccount($row);
            $this->accountCache[$account->id] = $account; // cache'le
            $accounts[] = $account;
        }

        return $accounts;
    }

    /**
     * Belirli kanaldaki varsayılan (is_default = 1) AKTİF hesabı döndürür.
     * Geriye uyumluluk için: Manager() argümansız çağrıldığında bu hesap kullanılır.
     */
    public function findDefaultByChannel(string $channel): ?SenderAccount
    {
        $stmt = $this->db->prepare(
            'SELECT id, provider_key, channel, label, slug, config_json, is_active, is_default
             FROM sender_accounts
             WHERE channel = :ch AND is_active = 1 AND is_default = 1
             ORDER BY id ASC
             LIMIT 1'
        );
        $stmt->bindValue(':ch', $channel);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $account = $this->hydrateAccount($row);
        $this->accountCache[$account->id] = $account;
        return $account;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // BAŞLIK OKUMA
    // ─────────────────────────────────────────────────────────────────────────

    public function findHeaderById(int $id): SenderHeader
    {
        if (isset($this->headerCache[$id])) {
            return $this->headerCache[$id];
        }

        $stmt = $this->db->prepare(
            'SELECT id, sender_account_id, header, is_active, is_default
             FROM sender_headers
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException("[SENDER_HEADER] ID #{$id} bulunamadı.");
        }

        return $this->headerCache[$id] = $this->hydrateHeader($row);
    }

    /**
     * Belirli hesabın AKTİF tüm başlıklarını döndürür. Varsayılan başlık başta gelir.
     *
     * @return SenderHeader[]
     */
    public function listHeadersByAccount(int $accountId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, sender_account_id, header, is_active, is_default
             FROM sender_headers
             WHERE sender_account_id = :aid AND is_active = 1
             ORDER BY is_default DESC, header ASC'
        );
        $stmt->bindValue(':aid', $accountId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $headers = [];
        foreach ($rows as $row) {
            $header = $this->hydrateHeader($row);
            $this->headerCache[$header->id] = $header;
            $headers[] = $header;
        }

        return $headers;
    }

    public function findDefaultHeaderForAccount(int $accountId): ?SenderHeader
    {
        $stmt = $this->db->prepare(
            'SELECT id, sender_account_id, header, is_active, is_default
             FROM sender_headers
             WHERE sender_account_id = :aid AND is_active = 1 AND is_default = 1
             ORDER BY id ASC
             LIMIT 1'
        );
        $stmt->bindValue(':aid', $accountId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $header = $this->hydrateHeader($row);
        $this->headerCache[$header->id] = $header;
        return $header;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE — HYDRATION
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Bir satırı SenderAccount value object'ine çevirir; config_json'u decrypt eder.
     *
     * @param array<string, mixed> $row
     */
    private function hydrateAccount(array $row): SenderAccount
    {
        // Şifre çözme sadece bu noktada yapılır; hata olursa orijinal mesajı SAKLA,
        // çağıran katmana yumuşatılmış hata fırlat (anahtar/algoritma detayı sızmasın).
        try {
            $config = ConfigCipher::decrypt((string) $row['config_json']);
        } catch (RuntimeException $e) {
            Logger::error('[SENDER_ACCOUNT_REPO] config_json decrypt başarısız: ' . $e->getMessage(), [
                'account_id' => (int) $row['id'],
            ]);
            throw new RuntimeException("[SENDER_ACCOUNT] Hesap #{$row['id']} kimlik bilgisi çözülemedi.");
        }

        return new SenderAccount(
            id:          (int) $row['id'],
            providerKey: (string) $row['provider_key'],
            channel:     (string) $row['channel'],
            label:       (string) $row['label'],
            slug:        (string) $row['slug'],
            config:      $config,
            isActive:    (bool) $row['is_active'],
            isDefault:   (bool) $row['is_default'],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateHeader(array $row): SenderHeader
    {
        return new SenderHeader(
            id:              (int) $row['id'],
            senderAccountId: (int) $row['sender_account_id'],
            header:          (string) $row['header'],
            isActive:        (bool) $row['is_active'],
            isDefault:       (bool) $row['is_default'],
        );
    }
}
