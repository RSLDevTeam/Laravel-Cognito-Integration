<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Contracts\LegacyIdentityAuthorizer;
use RSL\LaravelCognito\Data\RemoteUser;

/** Test fixture represents host ownership proof, not a production implementation. */
final class ProvenLegacyOwnership implements LegacyIdentityAuthorizer
{
    public function authorize(Authenticatable $user, ?RemoteUser $candidate): void {}
}
