<?php

/**
 * [MODÜL: SMS MANAGER]
 *
 * Amaç: Bir SenderAccount'a göre uygun SMS driver'ını üretir, yetenek (capability)
 * temelli fallback katmanı sunar ve hesap-bağlı başlık (header) seçimini yönetir.
 *
 * @solid
 *   SRP : Driver seçimi + delegasyon + fallback. Gönderim mantığı driver'da.
 *   OCP : Yeni sağlayıcı eklemek = ProviderRegistry'ye case. Bu sınıf değişmez.
 *   DIP : Çağıranlar SmsManager'a bağımlıdır, concrete driver'a değil.
 *
 * Fallback Prensibi:
 *   - Driver bir yeteneği destekliyorsa doğrudan ona devredilir.
 *   - Desteklemiyorsa SmsManager kendi fallback'ini çalıştırır.
 *
 * Kullanım:
 *   $sms = SmsManager::forAccount(3);
 *   $sms->send('905XXX...', 'Mesaj', ['header' => 'OK ILETISIM']);
 *   $sms->sendToMany(['905XXX','905YYY'], 'Toplu', ['header' => 'OK GENCLIK']);
 *
 * Başlık (Header) Seçimi:
 *   - $options['header'] verilirse o kullanılır.
 *   - Verilmezse driver kendi default header'ını kullanır (config.defaultHeader).
 *   - Kampanya akışında create.php; sender_headers tablosundan seçilen ID'yi
 *     çözüp header string'ini bu $options['header']'a iletir.
 */

require_once __DIR__ . '/SmsDriverInterface.php';
require_once __DIR__ . '/Capabilities/SupportsBulkSending.php';
require_once __DIR__ . '/Capabilities/SupportsPersonalizedSending.php';
require_once __DIR__ . '/Capabilities/SupportsCreditCheck.php';
require_once __DIR__ . '/Capabilities/SupportsSenderHeaders.php';
require_once __DIR__ . '/Capabilities/SupportsDeliveryReport.php';
require_once __DIR__ . '/Capabilities/SupportsScheduleManagement.php';
require_once __DIR__ . '/../Providers/ProviderRegistry.php';
require_once __DIR__ . '/../Providers/SenderAccountRepository.php';

class SmsManager
{
    private SmsDriverInterface $driver;
    private SenderAccount      $account;

    /**
     * Constructor SenderAccount alır (DIP).
     *
     * Geriye uyumluluk: string|null argümanı kabul eder ve sms kanalının
     * is_default=1 hesabını kullanır. Eski `new SmsManager()` ve
     * `new SmsManager('interaktif')` çağrıları çalışmaya devam eder; ancak
     * driver seçimi artık DB hesabından gelir, .env'den DEĞİL.
     *
     * @param SenderAccount|string|null $accountOrLegacy
     */
    public function __construct(SenderAccount|string|null $accountOrLegacy = null)
    {
        if (!($accountOrLegacy instanceof SenderAccount)) {
            $repo    = new SenderAccountRepository();
            $account = $repo->findDefaultByChannel('sms');
            if ($account === null) {
                throw new RuntimeException(
                    "[SMS_MANAGER] SMS kanalında varsayılan (is_default=1) hesap bulunamadı. " .
                    "sender_accounts seeder'ını çalıştırın."
                );
            }
        } else {
            $account = $accountOrLegacy;
        }

        if ($account->channel !== 'sms') {
            throw new RuntimeException(
                "[SMS_MANAGER] Hesap #{$account->id} 'sms' kanalına ait değil (channel={$account->channel})."
            );
        }

        $driver = ProviderRegistry::createDriver($account);
        if (!($driver instanceof SmsDriverInterface)) {
            throw new RuntimeException(
                "[SMS_MANAGER] '{$account->providerKey}' SMS driver üretmedi."
            );
        }

        $this->account = $account;
        $this->driver  = $driver;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // STATIC FACTORY'LER
    // ─────────────────────────────────────────────────────────────────────────

    public static function forAccount(int $senderAccountId, ?SenderAccountRepository $repo = null): self
    {
        $repo    = $repo ?? new SenderAccountRepository();
        $account = $repo->findById($senderAccountId);
        return new self($account);
    }

    /**
     * SMS kanalında is_default = 1 olan hesabı kullan. Eski tek-hesaplı
     * (.env tabanlı) çağrıların geçiş döneminde çalışmasını sağlar.
     *
     * @throws RuntimeException Varsayılan hesap yoksa
     */
    public static function default(?SenderAccountRepository $repo = null): self
    {
        $repo    = $repo ?? new SenderAccountRepository();
        $account = $repo->findDefaultByChannel('sms');
        if ($account === null) {
            throw new RuntimeException(
                "[SMS_MANAGER] SMS kanalında varsayılan (is_default=1) hesap bulunamadı. " .
                "Seeder'ı çalıştırın veya bir hesabı varsayılan yapın."
            );
        }
        return new self($account);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // TEMEL GÖNDERİM
    // ─────────────────────────────────────────────────────────────────────────

    public function getAccount(): SenderAccount
    {
        return $this->account;
    }

    public function send(string $to, string $message, array $options = []): array
    {
        return $this->driver->send($to, $message, $options);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // YETENEK METODLARI — destekleniyorsa driver'a devredilir, yoksa fallback
    // ─────────────────────────────────────────────────────────────────────────

    public function sendToMany(array $numbers, string $message, array $options = []): array
    {
        if ($this->driver instanceof SupportsBulkSending) {
            return $this->driver->sendToMany($numbers, $message, $options);
        }

        // Fallback: döngüsel tekil gönderim
        $results = [];
        foreach ($numbers as $number) {
            $result    = $this->driver->send($number, $message, $options);
            $results[] = array_merge(['gsm' => $number], $result);
        }

        $allSuccess = array_reduce($results, fn($carry, $r) => $carry && ($r['success'] ?? false), true);

        return [
            'success'          => $allSuccess,
            'dlr_id'           => null,
            'driver'           => $this->driver->getName(),
            'recipients_count' => count($results),
            'results'          => $results,
            'fallback'         => true,
        ];
    }

    public function sendPersonalized(array $messages, array $options = []): array
    {
        if ($this->driver instanceof SupportsPersonalizedSending) {
            return $this->driver->sendPersonalized($messages, $options);
        }

        $results = [];
        foreach ($messages as $item) {
            $gsm     = $item['gsm']     ?? '';
            $message = $item['message'] ?? '';

            if (empty($gsm) || empty($message)) {
                $results[] = ['gsm' => $gsm, 'success' => false, 'error' => 'gsm veya message eksik'];
                continue;
            }

            $result    = $this->driver->send($gsm, $message, $options);
            $results[] = array_merge(['gsm' => $gsm], $result);
        }

        $allSuccess = array_reduce($results, fn($carry, $r) => $carry && ($r['success'] ?? false), true);

        return [
            'success'        => $allSuccess,
            'dlr_id'         => null,
            'driver'         => $this->driver->getName(),
            'messages_count' => count($results),
            'results'        => $results,
            'fallback'       => true,
        ];
    }

    public function checkCredit(): array
    {
        if ($this->driver instanceof SupportsCreditCheck) {
            return $this->driver->checkCredit();
        }

        return [
            'success' => false,
            'credits' => null,
            'error'   => 'Aktif SMS sağlayıcısı kredi sorgulama özelliğini desteklemiyor.',
        ];
    }

    public function getDefaultHeader(): string
    {
        if ($this->driver instanceof SupportsSenderHeaders) {
            return $this->driver->getDefaultHeader();
        }

        return '';
    }

    public function getAvailableHeaders(): array
    {
        if ($this->driver instanceof SupportsSenderHeaders) {
            return $this->driver->getAvailableHeaders();
        }

        return [];
    }

    public function getDeliveryReport(string $dlrId): array
    {
        if ($this->driver instanceof SupportsDeliveryReport) {
            return $this->driver->getDeliveryReport($dlrId);
        }

        return [
            'success'    => false,
            'completed'  => false,
            'recipients' => [],
            'error'      => 'Aktif SMS sağlayıcısı teslimat raporu özelliğini desteklemiyor.',
        ];
    }

    public function cancelSending(string $campaignId): array
    {
        if ($this->driver instanceof SupportsScheduleManagement) {
            return $this->driver->cancelSending($campaignId);
        }

        return [
            'success'    => false,
            'error'      => 'Aktif SMS sağlayıcısı gönderim iptali özelliğini desteklemiyor.',
            'error_code' => null,
        ];
    }

    public function getCampaignList(int $page = 0): array
    {
        if ($this->driver instanceof SupportsScheduleManagement) {
            return $this->driver->getCampaignList($page);
        }

        return [
            'success'      => false,
            'campaign_ids' => [],
            'error'        => 'Aktif SMS sağlayıcısı kampanya listeleme özelliğini desteklemiyor.',
        ];
    }

    /**
     * Aktif driver'ın belirtilen yeteneği destekleyip desteklemediğini kontrol et.
     *
     * Kullanım: $sms->supports('SupportsBulkSending')
     */
    public function supports(string $capability): bool
    {
        return $this->driver instanceof $capability;
    }
}
