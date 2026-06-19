<?php

/**
 * [YETENEk: İLETİM RAPORU (DLR) SORGULAMA]
 *
 * Amaç: SMS gönderimi sonrası her numaraya ulaşıp ulaşmadığını
 * öğrenmek için teslimat raporu (Delivery Report) destekleyen
 * sağlayıcılar bu interface'i implement eder.
 *
 * Mimar Notu (ISP):
 *   - DLR sorgulama, gönderimden hemen sonra yapılmamalıdır.
 *     Sistem mesajı işlerken veriler henüz hazır olmayabilir.
 *   - dlrId, SMS gönderimi sırasında dönen 'dlr_id' alanından alınır.
 *
 * İletim Durum Kodları (Interaktif referansı):
 *   0 = WAITING   — SMS henüz gönderilmedi
 *   5 = PENDING   — SMS gönderildi, bilgi bekleniyor
 *   6 = FAIL      — SMS ulaşmadı
 *   9 = SUCCESS   — SMS iletildi
 */
interface SupportsDeliveryReport
{
    /**
     * Belirli bir gönderime ait teslimat raporunu sorgula.
     *
     * @param string $dlrId send() / sendToMany() / sendPersonalized() sonucu dönen dlr_id
     * @return array [
     *   'success'      => bool,
     *   'completed'    => bool,       // rapor son halini aldı mı (artık güncellenmeyecek mi)
     *   'recipients'   => [           // numara bazlı durum listesi
     *     ['gsm' => '905XXX', 'status' => 'SUCCESS'|'FAIL'|'PENDING'|'WAITING'],
     *     ...
     *   ],
     *   'error'        => string|null
     * ]
     */
    public function getDeliveryReport(string $dlrId): array;
}
