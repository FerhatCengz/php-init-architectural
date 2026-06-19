<?php
/**
 * [MODÜL: ADAY BİLGİ SİSTEMİ]
 * Amaç: Adayların OAuth kimlik bağlantılarını yönetir.
 */
require_once __DIR__ . '/AdvancedBaseModel.php';

class OAuthIdentity extends AdvancedBaseModel {
    public function __construct()
    {
        parent::__construct(null, 'oauth_identities');
    }

    /**
     * Provider ve Provider ID (sub) ile kaydı bulur
     * @param string $provider
     * @param string $providerId
     * @return array|null
     */
    public function findByProviderAndId(string $provider, string $providerId): ?array {
        $sql = "SELECT * FROM {$this->table} WHERE provider = :provider AND provider_id = :provider_id LIMIT 1";
        $stmt = $this->entity_conn->prepare($sql);
        $stmt->execute([
            'provider' => $provider,
            'provider_id' => $providerId
        ]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Yeni bir kimlik bağlantısı ekler
     * @param string $candidateId
     * @param string $provider
     * @param OAuthUserPayload $payload
     * @return string Oluşturulan kaydın ID'si
     */
    public function linkIdentity(string $candidateId, string $provider, OAuthUserPayload $payload): string {
        $id = $this->generateUUID();
        $data = [
            'id' => $id,
            'candidate_id' => $candidateId,
            'provider' => $provider,
            'provider_id' => $payload->providerId,
            'provider_email' => $payload->email,
            'provider_name' => $payload->name,
            'provider_avatar' => $payload->avatar,
            'raw_profile' => json_encode($payload->rawProfile)
        ];

        // parent::create veya db insert
        $columns = implode(', ', array_keys($data));
        $placeholders = ':' . implode(', :', array_keys($data));
        
        // Race Condition Önlemi: Aynı anda çift tıklama gelirse duplicate hatası yerine görmezden gelir.
        $sql = "INSERT IGNORE INTO {$this->table} ($columns) VALUES ($placeholders)";
        $stmt = $this->entity_conn->prepare($sql);
        $stmt->execute($data);

        return $id;
    }

    /**
     * Son giriş zamanını günceller
     * @param string $id
     * @return void
     */
    public function updateLastLogin(string $id): void {
        $sql = "UPDATE {$this->table} SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id";
        $stmt = $this->entity_conn->prepare($sql);
        $stmt->execute(['id' => $id]);
    }
}
