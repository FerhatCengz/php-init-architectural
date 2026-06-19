<?php
/**
 * [YARDIMCI: MAIL AUDIT LOGGER]
 * Her gönderilen maili JSONL formatında loglar.
 *
 * Çıktı: public/logs/mail-YYYY-MM-DD.jsonl
 * Format (her satır bağımsız JSON nesnesi):
 * {
 *   "ts":                 "2026-05-14T10:30:00+03:00",
 *   "company_id":         5,
 *   "user_id":            12,
 *   "mail_job_id":        null,          // kuyruğa alınan batch ise ID, senkron ise null
 *   "sender_account_id":  3,
 *   "provider":           "AWSSes",      // SenderAccount.providerKey
 *   "from_email":         "hr@example.com",
 *   "from_name":          "Örnek Şirket",
 *   "to":                 "aday@example.com",
 *   "subject":            "Mülakat Daveti",
 *   "success":            true,
 *   "message_id":         "0100018e...", // sağlayıcı mesaj ID'si
 *   "error":              null
 * }
 */
class MailAuditLogger
{
    private static string $logDir = __DIR__ . '/../logs';

    public static function record(array $entry): void
    {
        $dir = self::$logDir;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $file = $dir . '/mail-' . date('Y-m-d') . '.jsonl';
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}
