<?php

namespace RSL\LaravelCognito\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/** Bind an adapter for a role column, relation, Spatie, or the host's existing permissions system. */
interface RoleAdapter
{
    /** @return list<string> Current local roles. */
    public function roles(Authenticatable $user): array;

    /** Replace roles atomically as part of the caller's database transaction. */
    public function replace(Authenticatable $user, array $roles): void;
}
