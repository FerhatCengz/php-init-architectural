<?php
class OAuthUserPayload {
    public function __construct(
        public readonly string $providerId,
        public readonly string $email,
        public readonly string $name,
        public readonly ?string $avatar,
        public readonly array $rawProfile
    ) {}
}
