<?php

/**
 * [VALUE OBJECT: SENDER HEADER]
 *
 * Amaç: sender_headers tablosundaki bir SMS gönderici başlığı kaydının
 * bellekteki tipli temsili. SMS hesabına bağlıdır.
 *
 * @solid
 *   SRP : Yalnızca veri taşır; iş mantığı yok (immutable DTO).
 */
final class SenderHeader
{
    /**
     * @param int    $id              Birincil anahtar (sender_headers.id)
     * @param int    $senderAccountId Bağlı olduğu SMS hesabı (sender_accounts.id)
     * @param string $header          Operatör onaylı başlık (örn: OK ILETISIM)
     * @param bool   $isActive        Aktif/pasif
     * @param bool   $isDefault       Hesabın varsayılan başlığı mı
     */
    public function __construct(
        public readonly int    $id,
        public readonly int    $senderAccountId,
        public readonly string $header,
        public readonly bool   $isActive,
        public readonly bool   $isDefault,
    ) {}
}
