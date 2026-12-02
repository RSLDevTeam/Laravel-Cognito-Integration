<?php

namespace Guestlist\LaravelCognito\Contracts;

use Guestlist\LaravelCognito\Data\VerifiedIdentity;
use Illuminate\Contracts\Auth\Authenticatable;

interface AccessPolicy
{
    public function allows(Authenticatable $user, VerifiedIdentity $identity): bool;
}
