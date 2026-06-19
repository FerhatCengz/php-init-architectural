<?php

/**
 * [YETENEk: TOPLU GÖNDERİM — 1-N TİPİ]
 *
 * Amaç: Aynı mesaj metnini birden fazla numaraya göndermek isteyen
 * sağlayıcılar bu interface'i implement eder.
 *
 * Mimar Notu (ISP):
 *   - Her sağlayıcı toplu gönderimi desteklemeyebilir.
 *   - Desteklemeyen driver bu interface'i implement etmez.
 *   - SmsManager bu durumda döngüsel send() fallback'i devreye sokar.
 */
interface SupportsBulkSending
{
    /**
     * Aynı mesajı birden fazla numaraya gönder (1-N tipi).
     * Sağlayıcı bunu tek HTTP isteğiyle yapabiliyorsa bu şekilde yapar.
     *
     * @param array  $numbers Alıcı numara listesi ['905XXX', '905YYY', ...]
     * @param string $message Tüm alıcılara gönderilecek aynı mesaj metni
     * @param array  $options Ek seçenekler (header, send_at vb.)
     * @return array Standart dönüş formatı
     */
    public function sendToMany(array $numbers, string $message, array $options = []): array;
}
