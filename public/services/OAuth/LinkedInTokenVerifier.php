<?php

class LinkedInTokenVerifier implements OAuthTokenVerifier {
    
    public function getProviderName(): string {
        return 'linkedin';
    }

    public function verify(array $credentials): OAuthUserPayload {
        if (empty($credentials['code']) || empty($credentials['redirect_uri'])) {
            throw new OAuthException('LinkedIn kimlik doğrulaması için code ve redirect_uri gereklidir.');
        }

        $clientId = EnvLoader::get('LINKEDIN_CLIENT_ID');
        $clientSecret = EnvLoader::get('LINKEDIN_CLIENT_SECRET');

        if (empty($clientId) || empty($clientSecret)) {
            throw new OAuthException('LinkedIn API ayarları sunucuda yapılandırılmamış.');
        }

        // 1. Authorization Code'u Token ile Takas Et (Server-to-Server)
        $tokenUrl = 'https://www.linkedin.com/oauth/v2/accessToken';
        $postData = http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $credentials['code'],
            'redirect_uri' => $credentials['redirect_uri'],
            'client_id' => $clientId,
            'client_secret' => $clientSecret
        ]);

        $ch = curl_init($tokenUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/x-www-form-urlencoded'
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || empty($response)) {
            $err = json_decode($response, true);
            $errorDesc = $err['error_description'] ?? 'Bilinmeyen hata';
            Logger::error("[OAUTH_LINKEDIN_FETCH_ERROR] HTTP $httpCode - Response: $response");
            throw new OAuthException('LinkedIn token alınamadı: ' . $errorDesc);
        }

        $tokenData = json_decode($response, true);
        if (empty($tokenData['id_token'])) {
            throw new OAuthException('LinkedIn yanıtında id_token bulunamadı.');
        }

        // 2. id_token Decode İşlemi (Signature verification opsiyoneldir çünkü HTTPS üzerinden backend-to-backend çekildi)
        $idTokenStr = $tokenData['id_token'];
        $parts = explode('.', $idTokenStr);
        if (count($parts) !== 3) {
            throw new OAuthException('Geçersiz LinkedIn JWT formatı.');
        }

        $payloadBase64Url = $parts[1];
        $payloadBase64 = strtr($payloadBase64Url, '-_', '+/');
        // Pad with =
        $padded = str_pad($payloadBase64, strlen($payloadBase64) % 4 === 0 ? strlen($payloadBase64) : strlen($payloadBase64) + (4 - (strlen($payloadBase64) % 4)), '=', STR_PAD_RIGHT);
        $payloadJson = base64_decode($padded);
        
        $payload = json_decode($payloadJson, true);

        if (!$payload || empty($payload['sub'])) {
            throw new OAuthException('LinkedIn JWT payload verisi okunamadı.');
        }

        if (empty($payload['email_verified'])) {
            throw new OAuthException('LinkedIn hesabındaki e-posta adresi doğrulanmamış.');
        }

        return new OAuthUserPayload(
            providerId: $payload['sub'],
            email: $payload['email'],
            name: $payload['name'] ?? trim(($payload['given_name'] ?? '') . ' ' . ($payload['family_name'] ?? '')),
            avatar: $payload['picture'] ?? null,
            rawProfile: $payload
        );
    }
}
