<?php

namespace RSL\LaravelCognito\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\LocalUsers;

/** Default admission policy: a persisted, active user of the configured host model. */
final class EloquentAccessPolicy implements AccessPolicy
{
    public function __construct(private LocalUsers $users) {}

    public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
    {
        $class = $this->users->modelClass();

        return $user instanceof Model && $user instanceof $class && $user->exists && $this->users->active($user);
    }
}
