<?php

namespace Example\Auth;

use Example\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Data\VerifiedIdentity;

final class LocalAccessPolicy implements AccessPolicy
{
    public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
    {
        return $user instanceof User && ! $user->trashed() && ! $user->disabled;
    }
}
