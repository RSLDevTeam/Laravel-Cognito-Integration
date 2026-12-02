<?php

namespace RSL\LaravelCognito\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Data\VerifiedIdentity;

interface AccessPolicy
{
    public function allows(Authenticatable $user, VerifiedIdentity $identity): bool;
}
