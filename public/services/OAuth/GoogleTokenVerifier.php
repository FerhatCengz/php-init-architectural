<?php

class GoogleTokenVerifier implements OAuthTokenVerifier {
    
    public function getProviderName(): string {
        return 'google';
    }

    public function verify(array $credentials): OAuthUserPayload {
        if (empty($credentials['id_token'])) {
            throw new OAuthException('Google kimlik doğrulaması için id_token gereklidir.');
        }
        $idToken = $credentials['id_token'];

        $clientId = EnvLoader::get('GOOGLE_CLIENT_ID');
        if (empty($clientId)) {
            throw new OAuthException('Google Client ID sunucuda yapılandırılmamış.');
        }

        $client = new \Google\Client(['client_id' => $clientId]);
        
        try {
            $payload = $client->verifyIdToken($idToken);
        } catch (\Exception $e) {
            throw new OAuthException("Token doğrulama servisi hatası: " . $e->getMessage());
        }
        
        if (!$payload) {
            throw new OAuthException('Google token doğrulanamadı (Geçersiz veya süresi dolmuş).');
        }

        if (empty($payload['email_verified'])) {
            throw new OAuthException('Google hesabındaki e-posta adresi doğrulanmamış.');
        }
        
        // Mimar Notu: "sub" alanı Google tarafındaki benzersiz (değişmez) kullanıcı ID'sidir.
        // Google avatar URL'sinin sonuna '=s96-c' gibi parametreler ekleyip küçük görsel veriyor.
        // Orijinal (yüksek kalite) görseli almak için bu uzantıyı Regex ile temizliyoruz.
        $avatar = null;
        if (!empty($payload['picture'])) {
            $avatar = preg_replace('/=s\d+-c$/i', '', $payload['picture']);
        }

        return new OAuthUserPayload(
            providerId: $payload['sub'],
            email: $payload['email'],
            name: $payload['name'] ?? '',
            avatar: $avatar,
            rawProfile: $payload
        );
    }
}
