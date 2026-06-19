<?php
/**
 * ============================================================================
 * ADMIN BİLDİRİM (NOTIFICATION) ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Amaç: SMS ve e-posta gönderim endpoint'lerinin yetki kontrolü ile
 * driver çözümleme mantığını tek yerde toplar.
 */

/**
 * İstek verisinden opsiyonel driver adını çıkarır.
 * Belirtilmezse null döner; servisler .env'deki varsayılanı kullanır.
 *
 * @param array $input $_GET veya getJsonInput() çıktısı
 * @return string|null Driver adı (ör. 'interaktif', 'aws') veya null
 */
function resolveDriverName(array $input): ?string
{
    $driver = $input['driver'] ?? null;
    if (!is_string($driver) || trim($driver) === '') {
        return null;
    }
    return trim($driver);
}
