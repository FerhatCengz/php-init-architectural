<?php

/**
 * [YETENEk: KİŞİSELLEŞTİRİLMİŞ TOPLU GÖNDERİM — N-N TİPİ]
 *
 * Amaç: Her alıcıya farklı mesaj metni gönderilmek istendiğinde kullanılır.
 * Örnek kullanım: aday adını içeren kişiselleştirilmiş SMS bildirimleri.
 *
 * Mimar Notu (ISP):
 *   - 1-N desteğinden bağımsız tanımlanmıştır.
 *   - Bir sağlayıcı N-N destekleyip 1-N desteklemeyebilir (ya da tersi).
 *   - SmsManager desteklemeyen driver için döngüsel send() fallback'i çalıştırır.
 */
interface SupportsPersonalizedSending
{
    /**
     * Her numaraya farklı mesaj gönder (N-N tipi).
     *
     * @param array $messages Gönderim listesi:
     *                        [
     *                          ['gsm' => '905XXX', 'message' => 'Merhaba Ali...'],
     *                          ['gsm' => '905YYY', 'message' => 'Merhaba Ayşe...'],
     *                        ]
     * @param array $options  Ek seçenekler (header, send_at vb.)
     * @return array Standart dönüş formatı
     */
    public function sendPersonalized(array $messages, array $options = []): array;
}
