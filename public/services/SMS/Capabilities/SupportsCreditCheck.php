<?php

/**
 * [YETENEk: KREDİ / BAKİYE SORGULAMA]
 *
 * Amaç: Hesap bakiyesini / kalan SMS kredisini sorgulamayı destekleyen
 * sağlayıcılar bu interface'i implement eder.
 *
 * Mimar Notu (ISP):
 *   - Bazı sağlayıcılar ücretlendirmeyi farklı modelde yapabilir
 *     (abonelik, paket vb.) ve kredi sorgulama sunmayabilir.
 *   - Desteklemeyen driver bu interface'i implement etmez.
 */
interface SupportsCreditCheck
{
    /**
     * Hesaptaki kalan SMS kredisini sorgula.
     *
     * @return array [
     *   'success' => bool,
     *   'credits' => int|null,   // kalan kredi miktarı
     *   'error'   => string|null
     * ]
     */
    public function checkCredit(): array;
}
