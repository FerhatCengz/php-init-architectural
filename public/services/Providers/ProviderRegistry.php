<?php

require_once __DIR__ . '/SenderAccount.php';
require_once __DIR__ . '/Configs/AwsSesConfig.php';
require_once __DIR__ . '/Configs/ElasticEmailConfig.php';
require_once __DIR__ . '/Configs/InteraktifConfig.php';
require_once __DIR__ . '/../Mail/Drivers/AwsSesDriver.php';
require_once __DIR__ . '/../Mail/Drivers/ElasticEmailDriver.php';
require_once __DIR__ . '/../SMS/Drivers/InteraktifSmsDriver.php';

/**
 * [REGISTRY: PROVIDER]
 *
 * Amaç: provider_key (DB'de saklanan string) → concrete driver instance üretmek
 * için merkezi factory tablosu. Yeni sağlayıcı eklemek = bu sınıfa tek bir
 * case eklemek; başka hiçbir kod değişmez (Open/Closed Principle).
 *
 * @solid
 *   OCP : Yeni sağlayıcı = yeni provider_key + yeni Config sınıfı + 1 case.
 *   DIP : Üst katman (Manager/DriverFactory) bu registry'ye bağımlıdır,
 *         concrete driver'a değil.
 *   LSP : Tüm dönen instance'lar ilgili interface'i (MailDriverInterface
 *         veya SmsDriverInterface) uygular; çağıran kod değişmez.
 *
 * Kayıtlı sağlayıcılar (provider_key → driver factory):
 *   - 'AWSSes'        → AwsSesDriver       (channel: email)
 *   - 'ElasticEmail'  → ElasticEmailDriver (channel: email)
 *   - 'InteraktifSms' → InteraktifSmsDriver(channel: sms)
 */
final class ProviderRegistry
{
    /**
     * Verilen hesabın provider_key'ine göre uygun driver instance'ı üretir.
     * Driver'a hesabın decrypt edilmiş config'i tipli Config nesnesi olarak
     * geçirilir; .env'e ASLA bakılmaz.
     *
     * @return MailDriverInterface|SmsDriverInterface
     * @throws RuntimeException Bilinmeyen provider_key
     */
    public static function createDriver(SenderAccount $account)
    {
        switch ($account->providerKey) {
            case 'AWSSes':
                return new AwsSesDriver(AwsSesConfig::fromArray($account->config), $account->id);

            case 'ElasticEmail':
                return new ElasticEmailDriver(ElasticEmailConfig::fromArray($account->config));

            case 'InteraktifSms':
                return new InteraktifSmsDriver(InteraktifConfig::fromArray($account->config));

            default:
                throw new RuntimeException(
                    "[PROVIDER_REGISTRY] Bilinmeyen sağlayıcı: '{$account->providerKey}'. " .
                    "Yeni bir sağlayıcı eklediyseniz ProviderRegistry'ye case ekleyin."
                );
        }
    }

    /**
     * UI listesinde her sağlayıcının insan-okunabilir adını göstermek için.
     * (Frontend rozet etiketi.)
     */
    public static function humanLabel(string $providerKey): string
    {
        return match ($providerKey) {
            'AWSSes'        => 'Amazon SES',
            'ElasticEmail'  => 'Elastic Email',
            'InteraktifSms' => 'Interaktif SMS',
            default         => $providerKey,
        };
    }
}
