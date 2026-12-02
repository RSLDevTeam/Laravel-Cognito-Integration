<?php

namespace RSL\LaravelCognito\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Data\VerifiedIdentity;

interface UserResolver
{
    public function resolve(VerifiedIdentity $identity): Authenticatable;
}
