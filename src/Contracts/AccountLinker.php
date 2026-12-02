<?php

namespace Guestlist\LaravelCognito\Contracts;

use Guestlist\LaravelCognito\Data\VerifiedIdentity;
use Illuminate\Contracts\Auth\Authenticatable;

interface AccountLinker
{
    /** Only call after authenticated ownership or an explicit administrator decision. Never email-match automatically. */
    public function link(Authenticatable $owner, VerifiedIdentity $identity): void;
}
