<?php

/**
 * [SERVİS: AWS SES RATE LIMITER]
 *
 * Amaç:
 *   AWS SES hesaplarının saniyelik gönderim limitini sender_account bazında
 *   server-side uygular. Limit değeri client'tan alınmaz; DB'deki
 *   sender_accounts.config_json içinde bulunan MaxSendRatePerSecond alanından
 *   gelir. Alan yoksa çağıran kod AwsSesConfig default'u olan 14/s değerini
 *   geçer.
 *
 * @solid
 *   SRP : Bu sınıf yalnızca hız limiti slot hesaplama/koordinasyonundan sorumludur.
 *         Mail içeriği, alıcı seçimi, AWS API çağrısı veya kampanya orkestrasyonu
 *         burada yapılmaz.
 *   DIP : Endpoint/uygulama akışı concrete AWS SDK davranışına değil, "slot al"
 *         davranışına bağımlıdır. Böylece throttling driver içine gömülmez.
 *   OCP : İleride dosya tabanlı kilit yerine Redis/MySQL tabanlı bir strateji
 *         gerekirse aynı public sözleşme korunarak iç uygulama değiştirilebilir.
 *
 * Eşzamanlılık Notu:
 *   PHP-FPM/XAMPP altında iki ayrı HTTP request aynı AWS hesabıyla kampanya
 *   gönderebilir. Sadece process içi sayaç kullanmak bu durumda yetersiz kalır.
 *   Bu nedenle sender_account_id bazlı state dosyası üzerinde flock() alınır.
 *   Lock tutulurken gerekirse kısa süre uyunur ve son gönderim timestamp'i
 *   atomik olarak güncellenir. Böylece aynı hesaptaki paralel request'ler toplamda
 *   MaxSendRatePerSecond değerini aşamaz.
 */
final class AwsSesRateLimiter
{
    private const STATE_DIR = 'YOUTHLEARN_ats/aws_ses_rate_limits';
    private const FALLBACK_MAX_SEND_RATE_PER_SECOND = 14.0;

    public function __construct(
        private readonly ?string $stateDir = null,
    ) {}

    /**
     * Verilen AWS sender account için bir gönderim slotu alınana kadar bekler.
     *
     * @param int   $senderAccountId  sender_accounts.id; limiter izolasyonu bu ID'ye göre yapılır.
     * @param float $maxPerSecond     DB config_json kaynaklı saniyelik limit.
     */
    public function waitForSlot(int $senderAccountId, float $maxPerSecond): void
    {
        $safeRate = $maxPerSecond > 0 ? $maxPerSecond : self::FALLBACK_MAX_SEND_RATE_PER_SECOND;
        $intervalSeconds = 1.0 / $safeRate;

        $path = $this->getStateFilePath($senderAccountId);
        $handle = fopen($path, 'c+');
        if ($handle === false) {
            // Rate limiter state dosyası açılamazsa gönderimi körlemesine hızlandırmak
            // yerine küçük ve güvenli bir fallback bekleme uygula. Böylece AWS'in
            // Throttling/Maximum sending rate exceeded hatasına düşme ihtimali azalır.
            usleep((int) ceil($intervalSeconds * 1_000_000));
            return;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                usleep((int) ceil($intervalSeconds * 1_000_000));
                return;
            }

            $lastSentAt = $this->readLastSentAt($handle);
            $now = microtime(true);
            $nextAllowedAt = $lastSentAt + $intervalSeconds;

            if ($lastSentAt > 0 && $now < $nextAllowedAt) {
                usleep((int) ceil(($nextAllowedAt - $now) * 1_000_000));
                $now = microtime(true);
            }

            $this->writeLastSentAt($handle, $now);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Limiter state dosyasının yolunu üretir ve dizini hazırlar.
     *
     * Mimar Notu:
     *   Dosya adı account bazlıdır. Farklı AWS hesapları birbirini bekletmez;
     *   aynı AWS hesabı ise tüm request'lerde tek shared saat kullanır.
     */
    private function getStateFilePath(int $senderAccountId): string
    {
        $baseDir = $this->stateDir
            ?? rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::STATE_DIR;

        if (!is_dir($baseDir) && !@mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
            // Dizin oluşturulamazsa fopen() aşağıda false döner ve waitForSlot()
            // güvenli fallback beklemesini uygular. Burada exception fırlatmıyoruz;
            // rate limiter altyapı korumasıdır, tek başına kampanya gönderimini
            // kullanıcıya görünür bir hataya çevirmemelidir.
        }

        return $baseDir . DIRECTORY_SEPARATOR . 'sender_account_' . $senderAccountId . '.lock';
    }

    private function readLastSentAt($handle): float
    {
        rewind($handle);
        $raw = stream_get_contents($handle);
        $value = trim((string) $raw);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function writeLastSentAt($handle, float $timestamp): void
    {
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, sprintf('%.6F', $timestamp));
        fflush($handle);
    }
}
