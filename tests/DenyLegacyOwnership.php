<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Contracts\LegacyIdentityAuthorizer;
use RSL\LaravelCognito\Data\RemoteUser;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class DenyLegacyOwnership implements LegacyIdentityAuthorizer
{
    public function authorize(Authenticatable $user, ?RemoteUser $candidate): void
    {
        throw new CognitoException('fresh_remote_ownership_required');
    }
}
