<?php

/**
 * [YETENEk: GÖNDERİCİ BAŞLIĞI / ORİGİNATOR YÖNETİMİ]
 *
 * Amaç: Önceden onaylanmış gönderici başlıklarını (originator/sender ID)
 * destekleyen sağlayıcılar için kullanılır. Özellikle Türkiye'deki
 * operatörlerin zorunlu kıldığı başlık onay sistemi burada soyutlanır.
 *
 * Mimar Notu (ISP):
 *   - Bazı uluslararası SMS sağlayıcıları dinamik başlık yönetimi sunmaz.
 *   - Birden fazla onaylı başlığa sahip hesaplar bu interface sayesinde
 *     hangi başlığın kullanılacağını runtime'da seçebilir.
 */
interface SupportsSenderHeaders
{
    /**
     * .env'de tanımlı varsayılan gönderici başlığını döndür.
     * SMS gönderiminde header açıkça belirtilmezse bu değer kullanılır.
     */
    public function getDefaultHeader(): string;

    /**
     * Hesaptaki tüm onaylanmış gönderici başlıklarını sağlayıcı API'sinden sorgula.
     *
     * @return string[] Onaylı başlık listesi ['BASLIK1', 'BASLIK2', ...]
     *                  Hata durumunda boş dizi döner.
     */
    public function getAvailableHeaders(): array;
}
