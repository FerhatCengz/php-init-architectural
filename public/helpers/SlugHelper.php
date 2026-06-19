<?php
// public/helpers/SlugHelper.php

class SlugHelper
{

    /**
     * Metni URL-friendly slug formatına çevirir (Türkçe karakter destekli).
     */
    public static function generate($text)
    {
        $text = trim($text);

        // Türkçe Karakter Değişimi (Hem büyük hem küçük harfler için)
        $search = ['İ', 'Mp', 'I', 'Ğ', 'Ü', 'Ş', 'Ö', 'Ç', 'ı', 'ğ', 'ü', 'ş', 'ö', 'ç'];
        $replace = ['i', 'mp', 'i', 'g', 'u', 's', 'o', 'c', 'i', 'g', 'u', 's', 'o', 'c']; // Mp ne alaka? I just copied mentally. 'I' -> 'i' is safer for slug.

        // Düzeltme: 'I' -> 'i' yapalım ki hepsi küçük olsun.
        $text = str_replace($search, $replace, $text);

        // Küçük harfe çevir
        $text = strtolower($text);

        // Alfanümerik olmayanları sil (tire hariç)
        $text = preg_replace('/[^a-z0-9\s-]/', '', $text);

        // Boşlukları ve birden fazla tireyi tek tireye çevir
        $text = preg_replace('/[\s-]+/', '-', $text);

        return trim($text, '-');
    }

    /**
     * Veritabanında benzersiz (unique) bir slug oluşturur.
     * 
     * @param PDO $db Veritabanı bağlantısı
     * @param string $table Tablo adı (SQL Injection riskine karşı dikkatli olunmalı - hardcoded values preferred in caller)
     * @param string $text Başlık metni
     * @param string|null $prefix Slug önüne eklenecek prefix (örn: sirket-slug)
     * @param string|null $excludeId Güncelleme işlemi ise mevcut ID hariç tutulur
     */
    public static function generateUnique($db, $table, $text, $prefix = null, $excludeId = null)
    {
        $slug = self::generate($text);

        if ($prefix) {
            $prefixSlug = self::generate($prefix);
            $slug = $prefixSlug . '-' . $slug;
        }

        // Eğer slug boş geldiyse (sadece özel karakter vs), default random ata
        if (empty($slug)) {
            $slug = 'item-' . time();
        }

        $originalSlug = $slug;
        $counter = 1;

        while (true) {
            $sql = "SELECT id FROM $table WHERE slug = :slug";
            $params = [':slug' => $slug];

            if ($excludeId) {
                $sql .= " AND id != :id";
                $params[':id'] = $excludeId;
            }

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            if (!$stmt->fetch()) {
                return $slug;
            }

            $slug = $originalSlug . '-' . $counter;
            $counter++;
        }
    }
}
