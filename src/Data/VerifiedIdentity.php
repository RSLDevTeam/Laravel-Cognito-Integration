<?php

namespace Guestlist\LaravelCognito\Data;

final readonly class VerifiedIdentity implements \JsonSerializable
{
    private array $claims;

    public string $issuer;

    public string $subject;

    public ?string $username;

    public ?string $email;

    public ?bool $emailVerified;

    public ?string $name;

    public ?string $givenName;

    public ?string $familyName;

    /** Construct only from the verifier's validated claims. OAuth tokens are never retained. */
    public function __construct(array $claims)
    {
        $this->issuer = $claims['iss'];
        $this->subject = $claims['sub'];
        $this->username = $claims['cognito:username'] ?? null;
        $this->email = $claims['email'] ?? null;
        $this->emailVerified = $claims['email_verified'] ?? null;
        $this->name = $claims['name'] ?? null;
        $this->givenName = $claims['given_name'] ?? null;
        $this->familyName = $claims['family_name'] ?? null;
        // Session proof and token material are deliberately excluded even from extra claims.
        foreach (['nonce', 'at_hash', 'c_hash', 'access_token', 'id_token', 'refresh_token', 'client_secret'] as $key) {
            unset($claims[$key]);
        }
        $this->claims = $claims;
    }

    public function hasClaim(string $name): bool
    {
        return array_key_exists($name, $this->claims);
    }

    public function claim(string $name): mixed
    {
        return $this->claims[$name] ?? null;
    }

    public function jsonSerialize(): array
    {
        return $this->claims;
    }
}
