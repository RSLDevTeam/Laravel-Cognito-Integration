<?php

namespace Guestlist\LaravelCognito\Data;

use Guestlist\LaravelCognito\Exceptions\CognitoException;

final readonly class RemoteUser
{
    public function __construct(public string $username, public array $attributes, public ?bool $enabled, public ?string $status) {}

    public static function fromArray(array $data): self
    {
        if (! is_string($data['Username'] ?? null) || $data['Username'] === '') {
            throw new CognitoException('invalid_admin_response');
        }
        $attributes = [];
        foreach ($data['UserAttributes'] ?? $data['Attributes'] ?? [] as $attribute) {
            if (is_string($attribute['Name'] ?? null) && is_string($attribute['Value'] ?? null)) {
                $attributes[$attribute['Name']] = $attribute['Value'];
            }
        }

        return new self($data['Username'], $attributes, $data['Enabled'] ?? null, $data['UserStatus'] ?? null);
    }

    public function emailVerified(): ?bool
    {
        return match ($this->attributes['email_verified'] ?? null) {
            'true' => true,'false' => false, default => null
        };
    }
}
