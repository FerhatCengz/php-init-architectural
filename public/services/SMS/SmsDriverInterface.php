<?php

/**
 * [MODÜL: SMS DRIVER INTERFACE — CORE SÖZLEŞME]
 *
 * Amaç: Tüm SMS sağlayıcılarının ortak olarak yapabildiği tek şeyi tanımlar.
 * Bu interface kasıtlı olarak minimal tutulur; "evrensel minimum" prensibi.
 *
 * Mimar Notu (ISP + DIP):
 *   - Interface Segregation: Tüm sağlayıcıların yapamayacağı metodlar buraya eklenmez.
 *     Ek yetenekler Capabilities/ altındaki ayrı interface'lerle tanımlanır.
 *   - Dependency Inversion: Üst katman (SmsManager) bu sözleşmeye bağımlıdır,
 *     concrete driver'a değil. Driver değişince çağıran kod değişmez.
 *
 * Standart Dönüş Formatı (tüm SMS metodlarında geçerlidir):
 *   [
 *     'success'    => bool,
 *     'dlr_id'     => string|null,   // teslimat raporu sorgulamak için kullanılır
 *     'driver'     => string,        // driver adı (loglama için)
 *     'error'      => string|null,   // hata mesajı (Türkçe açıklama)
 *     'error_code' => string|null,   // sağlayıcının ham hata kodu
 *   ]
 */
interface SmsDriverInterface
{
    /**
     * Tek numaraya tek mesaj gönder — tüm sağlayıcıların yapabildiği evrensel işlem.
     *
     * @param string $to      Alıcı telefon numarası (905XXXXXXXXX formatı önerilir)
     * @param string $message Gönderilecek mesaj metni
     * @param array  $options Ek seçenekler:
     *                        - header: string   Gönderici başlığı / originator
     *                        - send_at: string|DateTime  İleri tarihli gönderim ('YYYY-MM-DD HH:MM:SS')
     * @return array Standart dönüş formatı (yukarıda belgelenmiş)
     */
    public function send(string $to, string $message, array $options = []): array;

    /**
     * Driver kimliğini döndür — loglama ve hata ayıklama için.
     */
    public function getName(): string;
}
