<?php

/**
 * [VALUE OBJECT: SENDER ACCOUNT]
 *
 * Amaç: sender_accounts tablosundaki bir satırın bellekteki tipli temsili.
 * Repository tarafından üretilir, Driver/Factory'ye geçirilir.
 *
 * @solid
 *   SRP : Yalnızca veri taşır; iş mantığı yok (immutable DTO).
 *   DIP : Driver'lar bu sınıfa bağımlıdır, doğrudan DB'ye değil.
 *
 * Güvenlik: $config alanı ASLA log'a yazılmaz; sadece driver constructor'ında
 * okunur ve bellekte kullanılır.
 */
final class SenderAccount
{
    /**
     * @param int                    $id          Birincil anahtar (sender_accounts.id)
     * @param string                 $providerKey Driver registry anahtarı (AWSSes/ElasticEmail/InteraktifSms)
     * @param string                 $channel     'email' | 'sms'
     * @param string                 $label       UI'da gösterilen etiket
     * @param string                 $slug        URL-safe kısa kimlik
     * @param array<string, scalar>  $config      DEŞİFRE EDİLMİŞ kimlik bilgileri (AccessKey/SecretKey/...)
     * @param bool                   $isActive    Aktif/pasif
     * @param bool                   $isDefault   Aynı kanalda varsayılan mı
     */
    public function __construct(
        public readonly int    $id,
        public readonly string $providerKey,
        public readonly string $channel,
        public readonly string $label,
        public readonly string $slug,
        public readonly array  $config,
        public readonly bool   $isActive,
        public readonly bool   $isDefault,
    ) {}
}
