<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Contracts\RoleAdapter;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class RoleRules
{
    public function __construct(private Settings $settings) {}

    public function values(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (! is_string($value)) {
            throw new CognitoException('invalid_role_claim');
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== '')));
    }

    public function assertAllowed(VerifiedIdentity $identity): void
    {
        foreach ($this->values($identity->claim('custom:user_role')) as $role) {
            if (in_array($role, $this->settings->get('blocked_roles', []), true)) {
                throw new CognitoException('blocked_role');
            }
        }
    }

    public function adapter(): RoleAdapter
    {
        $class = $this->settings->get('roles.adapter');
        if (! is_string($class) || ! is_a($class, RoleAdapter::class, true)) {
            throw new CognitoException('role_adapter_required');
        }

        return app($class);
    }

    public function apply(Authenticatable $user, VerifiedIdentity $identity): void
    {
        $this->assertAllowed($identity);
        if ($this->settings->get('roles.enabled') !== true) {
            return;
        }
        $adapter = $this->adapter();
        $map = $this->settings->get('roles.map', []);
        $managed = [];
        foreach ($map as $roles) {
            $managed = array_merge($managed, (array) $roles);
        }
        $current = $adapter->roles($user);
        $preserve = $this->settings->get('roles.preserve', []);
        $desired = array_values(array_filter($current, fn ($role) => ! in_array($role, $managed, true) || in_array($role, $preserve, true)));
        foreach ($this->values($identity->claim($this->settings->get('roles.claim'))) as $value) {
            foreach ((array) ($map[$value] ?? []) as $role) {
                if (! is_string($role) || $role === '') {
                    throw new CognitoException('invalid_role_mapping');
                }
                // Privileged roles can be preserved, never granted from a remote claim.
                if (! in_array($role, $preserve, true)) {
                    $desired[] = $role;
                }
            }
        }
        $adapter->replace($user, array_values(array_unique($desired)));
    }
}
