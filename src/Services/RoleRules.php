<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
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
        foreach (array_unique(['custom:user_role', $this->settings->get('roles.claim')]) as $claim) {
            foreach ($this->values($identity->claim($claim)) as $role) {
                if (in_array($role, $this->settings->get('blocked_roles', []), true)) {
                    throw new CognitoException('blocked_role');
                }
            }
        }
    }

    public function protectedRoles(): array
    {
        $roles = $this->settings->get('roles.preserve', []);
        $highest = app(RoleSetup::class)->highestRole();
        if ($highest !== null && $this->settings->get('roles.adapter') === SpatieRoleAdapter::class) {
            $roles[] = $highest;
        }

        return array_values(array_unique($roles));
    }

    public function isProtected(string $role): bool
    {
        return in_array(mb_strtolower($role), array_map('mb_strtolower', $this->protectedRoles()), true);
    }

    public function adapter(): RoleAdapter
    {
        $class = $this->settings->get('roles.adapter');
        if (! is_string($class) || ! is_a($class, RoleAdapter::class, true)) {
            throw new CognitoException('role_adapter_required');
        }

        return app($class);
    }

    private function defaultRole(): ?string
    {
        $default = $this->settings->get('roles.default');

        return $this->settings->get('roles.adapter') === SpatieRoleAdapter::class
            && is_string($default) && $default !== '' && ! $this->isProtected($default) ? $default : null;
    }

    public function applyLocalDefault(Authenticatable $user): void
    {
        $default = $this->defaultRole();
        if ($default === null || $this->settings->get('roles.enabled') !== true) {
            return;
        }
        app(SpatieRoleAdapter::class)->assignDefault($user, $default);
    }

    public function apply(Authenticatable $user, VerifiedIdentity $identity): void
    {
        $this->assertAllowed($identity);
        if ($this->settings->get('roles.enabled') !== true) {
            return;
        }
        $adapter = $this->adapter();
        $map = $this->settings->get('roles.map', []);
        $default = $this->defaultRole();
        $managed = $default === null ? [] : [$default];
        foreach ($map as $roles) {
            $managed = array_merge($managed, (array) $roles);
        }
        $current = $adapter->roles($user);
        $desired = array_values(array_filter($current, fn ($role) => ! in_array($role, $managed, true) || $this->isProtected($role)));
        $values = $this->values($identity->claim($this->settings->get('roles.claim')));
        $mapped = [];
        foreach ($values as $value) {
            foreach ((array) ($map[$value] ?? []) as $role) {
                if (! is_string($role) || $role === '') {
                    throw new CognitoException('invalid_role_mapping');
                }
                // Roles preserved by the host application are managed locally.
                if (! $this->isProtected($role)) {
                    $mapped[] = $role;
                }
            }
        }
        if ($default !== null) {
            if ($adapter instanceof SpatieRoleAdapter && $mapped !== [] && $this->settings->get('roles.create_mapped') !== true) {
                $mapped = array_intersect($mapped, $adapter->existingRoles($mapped));
            }
            if ($mapped === []) {
                $mapped = [$default];
            }
        }
        $adapter->replace($user, array_values(array_unique(array_merge($desired, $mapped))));
    }
}
