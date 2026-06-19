<?php

/**
 * [MODÜL: PIPELINE İSİM NORMALİZASYONU]
 *
 * SRP: Pipeline isimlerini karşılaştırılabilir tek formata indirir.
 */
final class PipelineNameNormalizer
{
    public static function normalize(string $name): string
    {
        $value = mb_strtolower(trim($name), 'UTF-8');
        $value = str_replace(
            ['ç', 'ğ', 'ı', 'i', 'ö', 'ş', 'ü'],
            ['c', 'g', 'i', 'i', 'o', 's', 'u'],
            $value
        );

        return preg_replace('/[^a-z0-9]/', '', $value) ?? '';
    }
}
