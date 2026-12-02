<?php

namespace Example\Auth;

use Example\Models\User;
use Guestlist\LaravelCognito\Contracts\AccessPolicy;
use Guestlist\LaravelCognito\Data\VerifiedIdentity;
use Illuminate\Contracts\Auth\Authenticatable;

final class LocalAccessPolicy implements AccessPolicy
{
    public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
    {
        return $user instanceof User && ! $user->trashed() && ! $user->disabled;
    }
}
