<?php

/**
 * [YETENEK: GÖNDERİM KAPASİTESİ / KREDİ BİLGİSİ]
 *
 * Amaç: Bir sağlayıcının kampanya gönderimi öncesinde hesap düzeyinde
 * gösterilebilir kapasite bilgisi sunabildiğini belirtir.
 *
 * @solid
 *   ISP : Kapasite/kredi bilgisi tüm sağlayıcıların ortak zorunluluğu değildir;
 *         yalnızca destekleyen driver'lar bu interface'i implement eder.
 *   DIP : Üst katman provider adına veya concrete metoda değil, bu sözleşmeye
 *         bağımlı olur.
 */
interface SupportsSendingCapacity
{
    /**
     * UI'da gösterilecek kapasite bilgisini normalize edilmiş formatta döndürür.
     *
     * @return array{
     *   kind: string,
     *   quota: array<string, int|float>
     * }
     *
     * @throws RuntimeException Kapasite bilgisi sağlayıcıdan alınamazsa
     */
    public function getSendingCapacity(): array;
}
