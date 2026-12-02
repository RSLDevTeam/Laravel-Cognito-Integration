<?php

namespace Guestlist\LaravelCognito\Contracts;

use Guestlist\LaravelCognito\Data\VerifiedIdentity;
use Illuminate\Contracts\Auth\Authenticatable;

interface UserResolver
{
    public function resolve(VerifiedIdentity $identity): Authenticatable;
}
