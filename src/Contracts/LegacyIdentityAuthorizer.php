<?php

namespace RSL\LaravelCognito\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Data\RemoteUser;

interface LegacyIdentityAuthorizer
{
    /** Require fresh remote ownership proof or an explicitly authorized legacy migration.
     * Email equality, even verified, is not sufficient. Must throw on denial.
     * A null candidate authorizes creation only. Called before any link or remote write.
     */
    public function authorize(Authenticatable $user, ?RemoteUser $candidate): void;
}
