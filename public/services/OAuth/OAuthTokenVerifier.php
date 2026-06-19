<?php
require_once __DIR__ . '/OAuthUserPayload.php';
require_once __DIR__ . '/OAuthException.php';
require_once __DIR__ . '/GoogleTokenVerifier.php';
require_once __DIR__ . '/LinkedInTokenVerifier.php';
require_once __DIR__ . '/FacebookTokenVerifier.php';

interface OAuthTokenVerifier {
    /**
     * @param array $credentials
     * @return OAuthUserPayload
     * @throws OAuthException
     */
    public function verify(array $credentials): OAuthUserPayload;
    
    public function getProviderName(): string;
}

class OAuthTokenVerifierFactory {
    public static function create(string $provider): OAuthTokenVerifier {
        return match($provider) {
            'google'   => new GoogleTokenVerifier(),
            'linkedin' => new LinkedInTokenVerifier(),
            'facebook' => new FacebookTokenVerifier(),
            default    => throw new InvalidArgumentException("Desteklenmeyen provider: {$provider}")
        };
    }
}
