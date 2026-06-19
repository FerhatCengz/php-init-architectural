<?php
// helpers/Validator.php

use Rakit\Validation\Validator as RakitValidator;

class Validator
{
    /**
     * Verileri doğrular. Hata varsa Response::error ile yanıt döner ve işlemi keser.
     * 
     * @param array $data Doğrulanacak veri (Genelde $_POST)
     * @param array $rules Rakit Validation kuralları
     * @param array $attributes Alan adları (Aliases) - Örn: ['email' => 'E-posta']
     * @return array Doğrulanmış ve temizlenmiş veriler
     */
    public static function validate(array $data, array $rules, array $attributes = [])
    {
        $validator = new RakitValidator;

        // Türkçe mesajlar
        $validator->setMessages([
            'required' => ':attribute alanı zorunludur.',
            'email' => ':attribute geçerli bir e-posta adresi olmalıdır.',
            'min' => ':attribute en az :min karakter olmalıdır.',
            'max' => ':attribute en fazla :max karakter olmalıdır.',
            'numeric' => ':attribute sayısal bir değer olmalıdır.',
            'url' => ':attribute geçerli bir URL olmalıdır.',
            'alpha_num' => ':attribute sadece harf ve rakam içerebilir.',
            'same' => ':attribute ile :field aynı olmalıdır.',
            'in' => ':attribute seçimi geçersiz.',
        ]);

        $validation = $validator->make($data, $rules);

        // Alias (Alan adları) tanımla
        if (!empty($attributes)) {
            $validation->setAliases($attributes);
        }

        // Doğrulama çalıştır
        $validation->validate();

        if ($validation->fails()) {
            // Hataları al
            $errors = $validation->errors();

            // Logla
            Logger::error('Validasyon Hatası', ['errors' => $errors->toArray(), 'input' => $data]);

            // Response::error ile dön (otomatik exit yapar)
            Response::error('Lütfen girilen bilgileri kontrol ediniz.', 422, $errors->firstOfAll());
        }

        // Başarılı ise doğrulanmış verileri (sadece kural tanımlı olanları) döndür
        return $validation->getValidData();
    }
}
