<?php
/**
 * [MODÜL: MAIL DRIVER INTERFACE]
 * Amaç: Tüm mail sürücülerinin uyması gereken sözleşmeyi tanımlar.
 *
 * Mimar Notu:
 *   - ISP (Interface Segregation): Her sürücü sadece bu interface'i implement eder.
 *   - DIP (Dependency Inversion): Üst katman (MailManager) concrete class'a değil,
 *     bu sözleşmeye bağımlıdır.
 *   - getFromEmail / getFromName: Gönderici bilgisi sürücüye özel .env key'lerinden
 *     okunur. Bu sayede AWS ve Elastic için farklı "from" adresi kullanılabilir.
 */
interface MailDriverInterface
{
    /**
     * E-posta gönder
     *
     * @param string $to      Alıcı e-posta
     * @param string $subject Konu
     * @param string $body    İçerik (HTML)
     * @param array  $options Ek seçenekler:
     *                        - attachments: [['path', 'name', 'mime'], ...]
     *                        - fromEmail, fromName, cc, bcc, replyTo, textBody
     * @return array ['success' => bool, 'message_id' => string, 'error' => string]
     */
    public function send(string $to, string $subject, string $body, array $options = []): array;

    /**
     * Sürücü kimliğini döndür (loglama için)
     */
    public function getName(): string;

    /**
     * Bu sürücüye ait varsayılan gönderici e-posta adresini döndür.
     * .env'den okunur; AWS için AWS_SES_FROM_EMAIL, Elastic için ELASTIC_MAIL_FROM_EMAIL.
     */
    public function getFromEmail(): string;

    /**
     * Bu sürücüye ait varsayılan gönderici adını döndür.
     */
    public function getFromName(): string;
}
