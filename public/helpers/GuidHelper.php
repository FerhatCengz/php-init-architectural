<?php
// helpers/GuidHelper.php
// UUID/GUID Oluşturma Helper'ı

class GuidHelper
{
    /**
     * UUIDv4 formatında benzersiz kimlik üretir.
     * @return string 36 karakterlik GUID string (ör: 550e8400-e29b-41d4-a716-446655440000)
     */
    public static function generate(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff)
        );
    }
}
