<?php

require_once __DIR__ . '/SenderAccount.php';
require_once __DIR__ . '/SenderAccountRepository.php';
require_once __DIR__ . '/ProviderRegistry.php';
require_once __DIR__ . '/Capabilities/SupportsSendingCapacity.php';

/**
 * [SERVICE: SENDER ACCOUNT CAPACITY]
 *
 * Amaç: Aktif gönderici hesaplarının UI'da gösterilebilir kapasite/kredi
 * bilgisini provider bağımsız şekilde toplar.
 *
 * @solid
 *   SRP : Yalnızca hesap → kapasite DTO dönüşümünden sorumludur.
 *   OCP : Yeni sağlayıcı kapasite göstermek isterse driver'ı
 *         SupportsSendingCapacity implement eder; bu service değişmez.
 *   DIP : Concrete driver metodlarına değil, SupportsSendingCapacity
 *         sözleşmesine bağımlıdır.
 */
final class SenderAccountCapacityService
{
    /** @var array<int, int>|null */
    private ?array $reservedRecipientsByAccountId = null;

    public function __construct(
        private readonly ?SenderAccountRepository $repo = null,
        private readonly ?PDO $db = null,
    ) {}

    /**
     * Aktif email + sms hesaplarının kapasite/kredi durumunu listeler.
     *
     * @return array<int, array{
     *   id: int,
     *   label: string,
     *   provider_key: string,
     *   kind: string|null,
     *   quota: array<string, int|float>|null,
     *   error: string|null
     * }>
     */
    public function listActiveAccountCapacities(): array
    {
        $repo = $this->repo ?? new SenderAccountRepository();

        $accounts = array_merge(
            $repo->findActiveByChannel('email'),
            $repo->findActiveByChannel('sms')
        );

        return array_map([$this, 'buildCapacityRow'], $accounts);
    }

    /**
     * @return array{
     *   id: int,
     *   label: string,
     *   provider_key: string,
     *   kind: string|null,
     *   quota: array<string, int|float>|null,
     *   error: string|null
     * }
     */
    private function buildCapacityRow(SenderAccount $account): array
    {
        $row = [
            'id'           => $account->id,
            'label'        => $account->label,
            'provider_key' => $account->providerKey,
            'kind'         => null,
            'quota'        => null,
            'error'        => null,
        ];

        try {
            $driver = ProviderRegistry::createDriver($account);

            if (!($driver instanceof SupportsSendingCapacity)) {
                return $row;
            }

            $capacity = $driver->getSendingCapacity();

            $row['kind']  = (string) ($capacity['kind'] ?? '');
            $row['quota'] = is_array($capacity['quota'] ?? null) ? $capacity['quota'] : null;

            if ($row['kind'] === 'aws_ses' && is_array($row['quota'])) {
                $row['quota'] = $this->withAwsSesReservation($account, $row['quota']);
            }
        } catch (Throwable $e) {
            $row['error'] = $e->getMessage();
        }

        return $row;
    }

    /**
     * AWS'in rolling 24 saat kullanımına, aynı hesaptaki queued/sending kampanya
     * yükünü ekleyerek UI için gerçek kullanılabilir kotayı hesaplar.
     *
     * @param array<string, int|float> $quota
     * @return array<string, int|float>
     */
    private function withAwsSesReservation(SenderAccount $account, array $quota): array
    {
        $max24h = (float) ($quota['max_24h'] ?? 0);
        $sent24h = (float) ($quota['sent_24h'] ?? 0);
        $reserved = (float) ($this->reservedRecipientsByAccount()[$account->id] ?? 0);
        $effectiveUsed = $sent24h + $reserved;

        $quota['reserved'] = $reserved;
        $quota['effective_used_24h'] = $effectiveUsed;
        $quota['remaining_24h'] = max(0, $max24h - $effectiveUsed);

        return $quota;
    }

    /**
     * @return array<int, int>
     */
    private function reservedRecipientsByAccount(): array
    {
        if ($this->reservedRecipientsByAccountId !== null) {
            return $this->reservedRecipientsByAccountId;
        }

        $db = $this->db ?? DbConnection::getInstance()->getConnection();
        $stmt = $db->prepare("
            SELECT sender_account_id,
                   COALESCE(SUM(
                       CASE
                           WHEN total_recipients > (total_sent + total_failed)
                           THEN total_recipients - total_sent - total_failed
                           ELSE 0
                       END
                   ), 0) AS reserved
            FROM   campaigns
            WHERE  sender_account_id IS NOT NULL
              AND  status IN ('queued', 'sending')
            GROUP BY sender_account_id
        ");
        $stmt->execute();

        $reserved = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $accountId = (int) ($row['sender_account_id'] ?? 0);
            if ($accountId > 0) {
                $reserved[$accountId] = (int) ($row['reserved'] ?? 0);
            }
        }

        $this->reservedRecipientsByAccountId = $reserved;
        return $reserved;
    }
}
