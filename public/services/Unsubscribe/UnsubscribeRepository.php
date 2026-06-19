<?php

/**
 * unsubscribes tablosuna yazma işlemlerini kapsüller.
 * INSERT IGNORE ile idempotent — aynı kayıt tekrar eklenirse sessizce geçer.
 */
class UnsubscribeRepository
{
    public function __construct(private PDO $db) {}

    public function add(string $channel, string $recipient, string $reason): void
    {
        $stmt = $this->db->prepare('
            INSERT IGNORE INTO unsubscribes (channel, recipient, reason)
            VALUES (:channel, :recipient, :reason)
        ');
        $stmt->bindValue(':channel',   $channel,   PDO::PARAM_STR);
        $stmt->bindValue(':recipient', $recipient, PDO::PARAM_STR);
        $stmt->bindValue(':reason',    $reason,    PDO::PARAM_STR);
        $stmt->execute();
    }
}
