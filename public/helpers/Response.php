<?php
// helpers/Response.php

class Response
{
    /**
     * Başarılı işlem yanıtı döndürür.
     * * @param mixed $data İstemciye gönderilecek veri
     * @param string $message Opsiyonel başarı mesajı
     * @param int $code HTTP durum kodu (Default: 200)
     */
    public static function success($data = [], $message = 'İşlem başarılı.', $code = 200)
    {
        // 1. Veriyi JSON'a dönüştürmeden önce tiplerini (int, bool) akıllıca düzelt
        $formattedData = self::castTypes($data);

        self::json([
            'status' => 'success',
            'code' => $code,
            'message' => $message,
            'data' => $formattedData,
            'timestamp' => time()
        ], $code);
    }

    /**
     * Hata yanıtı döndürür.
     * * @param string|array $message Hata mesajı
     * @param int $code HTTP durum kodu (Default: 400)
     * @param mixed $errors Detaylı hata verileri (Opsiyonel)
     */
    public static function error($message = 'Bir hata oluştu.', $code = 400, $errors = null)
    {
        if (is_array($message)) {
            $response = $message;
            $response['timestamp'] = time();
            self::json($response, $code);
            return;
        }

        $response = [
            'status' => 'error',
            'code' => $code,
            'message' => $message,
            'timestamp' => time()
        ];

        if ($errors !== null) {
            $response['errors'] = self::castTypes($errors);
        }

        self::json($response, $code);
    }

    /**
     * JSON çıktısı üretir ve işlemi sonlandırır.
     */
    private static function json($data, $code)
    {
        // HTTP Kodunu ayarla
        http_response_code($code);

        // Headerları ayarla
        header('Content-Type: application/json; charset=utf-8');

        // JSON encode ve çıktı
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    /**
     * [AKILLI TİP DÖNÜŞTÜRÜCÜ]
     * Veritabanından string olarak gelen değerleri güvenli bir şekilde
     * Integer, Float ve Boolean tiplerine dönüştürür.
     * Telefon numarası (05...), TC vb. verileri bozmaz.
     */
    private static function castTypes($data)
    {
        if (is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                // İç içe diziler (nested arrays) için fonksiyonu tekrar çağır
                $result[$key] = self::castTypes($value);

                if (is_string($result[$key])) {
                    $val = $result[$key];

                    // 1. BOOLEAN DÖNÜŞÜMÜ ('is_', 'has_', 'can_', 'should_' ile başlayanlar)
                    // Örn: "is_favorite" => "0" (String) -> false (Boolean) olur.
                    if (is_string($key) && preg_match('/^(is_|has_|can_|should_)/', $key)) {
                        $result[$key] = filter_var($val, FILTER_VALIDATE_BOOLEAN);
                        continue;
                    }

                    // 2. ÖZEL STRING ALANLARINI KORUMA (Telefon, TCKN, IBAN vs. int yapılmamalı)
                    // Eğer anahtar (key) bu kelimelerden birini içeriyorsa string bırakır.
                    $stringKeys = ['phone', 'tel', 'tc', 'iban', 'zip', 'postal', 'tax', 'identity', 'password', 'token', 'id', 'uuid', 'slug'];
                    $isStringKey = false;
                    
                    if (is_string($key)) {
                        foreach ($stringKeys as $sKey) {
                            if (stripos($key, $sKey) !== false) {
                                $isStringKey = true;
                                break;
                            }
                        }
                    }

                    if (!$isStringKey) {
                        // 3. GÜVENLİ INTEGER DÖNÜŞÜMÜ
                        // Sadece "0" veya "1-9" ile başlayıp rakamla devam edenler.
                        // ÖNEMLİ: Bu regex sayesinde "0532..." gibi telefonlar eşleşmez, string kalır.
                        if (preg_match('/^-?(0|[1-9][0-9]*)$/', $val)) {
                            // Değer PHP limitlerini aşmıyorsa (örn: devasa ID'ler) integer yap
                            if ($val <= PHP_INT_MAX && $val >= PHP_INT_MIN) {
                                $result[$key] = (int) $val;
                            }
                        }
                        // 4. GÜVENLİ FLOAT DÖNÜŞÜMÜ (Örn: "12.50")
                        elseif (preg_match('/^-?(0|[1-9][0-9]*)\.[0-9]+$/', $val)) {
                            $result[$key] = (float) $val;
                        }
                    }
                }
            }
            return $result;
        }

        // Null veya zaten tipinde (int, bool) olan değerleri olduğu gibi geri döndür
        return $data;
    }
}