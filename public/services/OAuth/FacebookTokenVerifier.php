<?php

class FacebookTokenVerifier implements OAuthTokenVerifier {
    
    public function getProviderName(): string {
        return 'facebook';
    }

    public function verify(array $credentials): OAuthUserPayload {
        if (empty($credentials['access_token'])) {
            throw new OAuthException('Facebook kimlik doğrulaması için access_token gereklidir.');
        }

        $userToken = $credentials['access_token'];

        $appId = EnvLoader::get('FACEBOOK_APP_ID');
        $appSecret = EnvLoader::get('FACEBOOK_APP_SECRET');

        if (empty($appId) || empty($appSecret)) {
            throw new OAuthException('Facebook API ayarları sunucuda yapılandırılmamış.');
        }

        // 1. Confused Deputy Problem Önlemi: Token Doğrulama
        // Bu kullanıcının yolladığı token gerçekten bizim Facebook App'imize mi ait?
        $appAccessToken = $appId . '|' . $appSecret;
        $debugUrl = "https://graph.facebook.com/debug_token?input_token={$userToken}&access_token={$appAccessToken}";
        
        $debugResponse = file_get_contents($debugUrl);
        if (!$debugResponse) {
            throw new OAuthException('Facebook token doğrulama servisine ulaşılamadı.');
        }

        $debugData = json_decode($debugResponse, true);
        if (empty($debugData['data']['is_valid']) || $debugData['data']['is_valid'] !== true) {
            throw new OAuthException('Facebook token geçersiz veya kullanım süresi dolmuş.');
        }

        if ($debugData['data']['app_id'] !== $appId) {
            Logger::error("[OAUTH_FACEBOOK_HIJACK_ATTEMPT] Beklenen App ID: $appId, Gelen: " . $debugData['data']['app_id']);
            throw new OAuthException('Bu token farklı bir Facebook uygulamasına ait. Güvenlik sebebiyle reddedildi.');
        }

        // 2. Kullanıcı Verilerini Çekme (Yüksek kaliteli profil fotoğrafı ile birlikte)
        $fields = 'id,name,first_name,last_name,email,picture.width(800)';
        $meUrl = "https://graph.facebook.com/me?fields={$fields}&access_token={$userToken}";

        $meResponse = @file_get_contents($meUrl);
        if (!$meResponse) {
            throw new OAuthException('Facebook Graph API üzerinden kullanıcı bilgileri alınamadı.');
        }

        $payload = json_decode($meResponse, true);

        if (empty($payload['id'])) {
            throw new OAuthException('Facebook API geçerli bir kullanıcı ID dönmedi.');
        }

        if (empty($payload['email'])) {
            throw new OAuthException('Facebook hesabınızda e-posta adresi bulunmuyor veya erişim izni vermediniz. Kayıt olabilmek için e-posta zorunludur.');
        }

        // Profil resmini (high-res) extract etme
        $avatar = null;
        if (!empty($payload['picture']['data']['url']) && empty($payload['picture']['data']['is_silhouette'])) {
            $avatar = $payload['picture']['data']['url'];
        }

        return new OAuthUserPayload(
            providerId: $payload['id'],
            email: $payload['email'],
            name: $payload['name'] ?? trim(($payload['first_name'] ?? '') . ' ' . ($payload['last_name'] ?? '')),
            avatar: $avatar,
            rawProfile: $payload
        );
    }
}
