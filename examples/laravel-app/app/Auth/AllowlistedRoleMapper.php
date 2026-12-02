<?php

namespace Example\Auth;

use Guestlist\LaravelCognito\Data\VerifiedIdentity;

/** Optional, pure mapping. The example does NOT invoke this at login or persist roles. */
final class AllowlistedRoleMapper
{
    /** Replacement policy: missing/unknown claim removes all mapped roles. Local roles must be managed separately. */
    public function mappedRoles(VerifiedIdentity $identity, string $claim, array $allowlist): array
    {
        $value = $identity->claim($claim);
        if (! is_string($value) || ! array_key_exists($value, $allowlist) || ! is_string($allowlist[$value])) {
            return [];
        }

        return [$allowlist[$value]];
    }
}
