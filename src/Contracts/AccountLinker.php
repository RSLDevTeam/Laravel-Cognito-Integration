<?php

namespace RSL\LaravelCognito\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Data\VerifiedIdentity;

interface AccountLinker
{
    /** Only call after authenticated ownership or an explicit administrator decision. Never email-match automatically. */
    public function link(Authenticatable $owner, VerifiedIdentity $identity): void;
}
