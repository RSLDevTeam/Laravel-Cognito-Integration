<?php

namespace RSL\LaravelCognito\Data;

final readonly class LoginAttempt
{
    public function __construct(public string $state, public ?string $nonce, public ?string $verifier, public int $expiresAt, public string $redirectUri) {}

    public function challenge(): ?string
    {
        return $this->verifier === null ? null : rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }
}
