<?php

namespace Example\Auth;

use Example\Models\User;
use Guestlist\LaravelCognito\Contracts\AccountLinker;
use Guestlist\LaravelCognito\Data\VerifiedIdentity;
use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class AuthenticatedAccountLinker implements AccountLinker
{
    public function link(Authenticatable $owner, VerifiedIdentity $identity): void
    {
        // Deliberate call only from a separately authenticated ownership flow. Never part of resolve().
        if (! $owner instanceof User || ! Auth::guard('web')->check() || Auth::guard('web')->id() !== $owner->getAuthIdentifier()) {
            throw new CognitoException('authenticated_ownership_required');
        }
        DB::transaction(function () use ($owner, $identity) {
            $query = User::includingDeleted();
            $query->whereKey($owner->id);
            $query->lockForUpdate();
            $user = $query->firstOrFail();
            if ($user->trashed() || $user->disabled) {
                throw new CognitoException('local_account_disabled');
            }
            $existing = DB::table('cognito_identities')->where('issuer', $identity->issuer)->where('subject', $identity->subject)->first();
            if ($existing) {
                if ((string) $existing->user_id !== (string) $owner->id) {
                    throw new CognitoException('identity_already_owned');
                }

                return;
            }
            try {
                DB::table('cognito_identities')->insert(['issuer' => $identity->issuer, 'subject' => $identity->subject, 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
            } catch (QueryException) {
                throw new CognitoException('identity_link_conflict');
            }
        });
    }
}
