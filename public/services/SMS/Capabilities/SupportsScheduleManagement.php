<?php

/**
 * [YETENEk: İLERİ TARİHLİ GÖNDERİM YÖNETİMİ]
 *
 * Amaç: Zamanlanmış SMS gönderimlerini iptal etmek veya listelemek
 * isteyen sağlayıcılar bu interface'i implement eder.
 *
 * Mimar Notu (ISP):
 *   - İleri tarihli gönderim başlatmak için ayrı bir metod gerekmez;
 *     send() / sendToMany() / sendPersonalized() metodlarında
 *     $options['send_at'] parametresi ile tarih belirtilir.
 *   - Bu interface yalnızca zamanlanmış gönderimlerin YÖNETİMİ (iptal, listeleme)
 *     için kullanılır.
 *
 * İptal Kuralı:
 *   - Yalnızca henüz başlamamış "zamanlanmış" ve devam eden "zamana yayılmış"
 *     gönderiler iptal edilebilir.
 *   - Tamamlanmış veya "hemen" modunda gönderilen kampanyalar iptal edilemez.
 */
interface SupportsScheduleManagement
{
    /**
     * Zamanlanmış bir SMS gönderimini iptal et.
     *
     * @param string $campaignId İptal edilecek kampanya/gönderim numarası (dlr_id ile aynı)
     * @return array [
     *   'success'    => bool,
     *   'error'      => string|null,
     *   'error_code' => string|null
     * ]
     */
    public function cancelSending(string $campaignId): array;

    /**
     * Hesaptaki kampanya ID listesini sayfalı olarak sorgula.
     * Sıralama: yeniden eskiye.
     *
     * @param int $page Sayfa numarası (ilk sayfa 0)
     * @return array [
     *   'success'      => bool,
     *   'campaign_ids' => string[],   // kampanya ID listesi (max 50 adet)
     *   'error'        => string|null
     * ]
     */
    public function getCampaignList(int $page = 0): array;
}
