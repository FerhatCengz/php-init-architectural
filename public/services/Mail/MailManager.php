<?php
/**
 * [MODÜL: MAIL MANAGER]
 *
 * Amaç: Bir SenderAccount'a göre uygun mail driver'ını üretir ve yönetir.
 *
 * @solid
 *   SRP : Yalnızca driver seçimi + delegasyon. Gönderim mantığı driver'larda;
 *         hesap çözümü Repository'de; sağlayıcı eşlemesi Registry'de.
 *   OCP : Yeni sağlayıcı eklemek için ProviderRegistry'ye case eklemek YETER.
 *         Bu sınıf değişmez.
 *   DIP : Çağıranlar MailManager'a bağımlıdır, concrete driver'a değil.
 *
 * Kullanım Yolları:
 *   // Kampanya/endpoint hesap ID ile (önerilen):
 *   $mail = MailManager::forAccount(7);
 *
 *   // Varsayılan hesabı kullan (geçiş döneminde / .env yerine):
 *   $mail = MailManager::default('email');
 *
 *   // Hazır SenderAccount nesnesi varsa:
 *   $mail = new MailManager($account);
 */

require_once __DIR__ . '/MailDriverInterface.php';
require_once __DIR__ . '/../Providers/ProviderRegistry.php';
require_once __DIR__ . '/../Providers/SenderAccountRepository.php';
require_once __DIR__ . '/../../helpers/MailAuditLogger.php';

class MailManager
{
    private MailDriverInterface $driver;
    private SenderAccount       $account;
    private array               $logContext = [];

    /**
     * Constructor SenderAccount alır (DIP).
     *
     * Geriye uyumluluk: string|null argümanı kabul eder ve email kanalının
     * is_default=1 hesabını kullanır. Eski `new MailManager()` ve
     * `new MailManager('aws')` çağrıları bu yolla çalışmaya devam eder; ancak
     * artık driver seçimi DB hesabından gelir, .env'den DEĞİL.
     *
     * Yeni kod direkt SenderAccount geçmeli veya forAccount() / default()
     * static factory'lerini kullanmalı.
     *
     * @param SenderAccount|string|null $accountOrLegacy SenderAccount → yeni;
     *                                                   string|null   → legacy
     */
    public function __construct(SenderAccount|string|null $accountOrLegacy = null)
    {
        // Legacy path: argümansız veya driver-name string → varsayılan email hesabı.
        if (!($accountOrLegacy instanceof SenderAccount)) {
            $repo    = new SenderAccountRepository();
            $account = $repo->findDefaultByChannel('email');
            if ($account === null) {
                throw new RuntimeException(
                    "[MAIL_MANAGER] Email kanalında varsayılan (is_default=1) hesap bulunamadı. " .
                    "sender_accounts seeder'ını çalıştırın."
                );
            }
        } else {
            $account = $accountOrLegacy;
        }

        if ($account->channel !== 'email') {
            throw new RuntimeException(
                "[MAIL_MANAGER] Hesap #{$account->id} 'email' kanalına ait değil (channel={$account->channel})."
            );
        }

        $driver = ProviderRegistry::createDriver($account);
        if (!($driver instanceof MailDriverInterface)) {
            throw new RuntimeException(
                "[MAIL_MANAGER] '{$account->providerKey}' email driver üretmedi."
            );
        }

        $this->account = $account;
        $this->driver  = $driver;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // STATIC FACTORY'LER
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Belirli bir gönderici hesap ID'si için manager üret.
     * Repository request-scope cache kullanır; aynı ID iki kez çağrılırsa
     * DB'ye sadece bir kez gidilir.
     */
    public static function forAccount(int $senderAccountId, ?SenderAccountRepository $repo = null): self
    {
        $repo    = $repo ?? new SenderAccountRepository();
        $account = $repo->findById($senderAccountId);
        return new self($account);
    }

    /**
     * Email kanalında is_default = 1 olan hesabı kullan. Eski tek-hesaplı
     * (.env tabanlı) çağrıların geçiş döneminde çalışmasını sağlar; ileride
     * tüm çağıran kod hesap ID geçtikçe kaldırılabilir.
     *
     * @throws RuntimeException Varsayılan hesap yoksa
     */
    public static function default(?SenderAccountRepository $repo = null): self
    {
        $repo    = $repo ?? new SenderAccountRepository();
        $account = $repo->findDefaultByChannel('email');
        if ($account === null) {
            throw new RuntimeException(
                "[MAIL_MANAGER] Email kanalında varsayılan (is_default=1) hesap bulunamadı. " .
                "Seeder'ı çalıştırın veya bir hesabı varsayılan yapın."
            );
        }
        return new self($account);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PUBLIC API
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Bu manager'ın bağlı olduğu hesabı döndür (audit ve UI için).
     */
    public function getAccount(): SenderAccount
    {
        return $this->account;
    }

    /**
     * Audit logu için bağlam bilgisi ata (company_id, user_id, mail_job_id).
     * send() / sendBatch() çağrısından önce çağrılmalı.
     */
    public function setContext(array $ctx): void
    {
        $this->logContext = $ctx;
    }

    public function send(string $to, string $subject, string $body, array $options = []): array
    {
        $result = $this->driver->send($to, $subject, $body, $options);

        MailAuditLogger::record([
            'ts'                => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'company_id'        => $this->logContext['company_id'] ?? null,
            'user_id'           => $this->logContext['user_id']    ?? null,
            'mail_job_id'       => $this->logContext['mail_job_id'] ?? null,
            'sender_account_id' => $this->account->id,
            'provider'          => $this->account->providerKey,
            'from_email'        => $options['fromEmail'] ?? null,
            'from_name'         => $options['fromName']  ?? null,
            'to'                => $to,
            'subject'           => $subject,
            'success'           => !empty($result['success']),
            'message_id'        => $result['message_id'] ?? null,
            'error'             => $result['error']       ?? null,
        ]);

        return $result;
    }

    public function getFromEmail(): string
    {
        return $this->driver->getFromEmail();
    }

    public function getFromName(): string
    {
        return $this->driver->getFromName();
    }

    /**
     * Toplu e-posta gönder — driver'ın server-side rate limiter'ı her send() çağrısında
     * waitForSlot() ile sıralanmayı yönetir, böylece SES "Maximum sending rate exceeded"
     * hatasına düşmez. Burada ek paralelizm uygulamıyoruz: AWS hesap limiti (örn. 14/sn)
     * üst sınırı zaten dispatch hızını belirler; async/promise yapısı net fayda sağlamadığı
     * gibi promise state bug riski getirir.
     *
     * @param array $recipients [['email','subject','body','options'], ...]
     * @return array [['email','result'], ...]
     */
    public function sendBatch(array $recipients): array
    {
        $results = [];
        $auditRows = [];
        $ts = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);

        foreach ($recipients as $item) {
            $email   = (string) ($item['email'] ?? '');
            if ($email === '') {
                continue;
            }
            $subject = (string) ($item['subject'] ?? '');
            $body    = (string) ($item['body']    ?? '');
            $options = (array)  ($item['options'] ?? []);

            try {
                $result = $this->driver->send($email, $subject, $body, $options);
            } catch (\Throwable $e) {
                $result = ['success' => false, 'error' => $e->getMessage()];
            }

            $results[] = ['email' => $email, 'result' => $result];

            $auditRows[] = [
                'ts'                => $ts,
                'company_id'        => $this->logContext['company_id']  ?? null,
                'user_id'           => $this->logContext['user_id']     ?? null,
                'mail_job_id'       => $this->logContext['mail_job_id'] ?? null,
                'sender_account_id' => $this->account->id,
                'provider'          => $this->account->providerKey,
                'from_email'        => $options['fromEmail'] ?? null,
                'from_name'         => $options['fromName']  ?? null,
                'to'                => $email,
                'subject'           => $subject,
                'success'           => !empty($result['success']),
                'message_id'        => $result['message_id'] ?? null,
                'error'             => $result['error']       ?? null,
            ];
        }

        foreach ($auditRows as $row) {
            MailAuditLogger::record($row);
        }

        return $results;
    }
}
