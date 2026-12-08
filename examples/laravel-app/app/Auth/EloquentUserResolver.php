<?php

namespace Example\Auth;

use Example\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\SyncContext;

final class EloquentUserResolver implements UserResolver
{
    public function __construct(private RoleRules $roles, private SyncContext $sync) {}

    public function resolve(VerifiedIdentity $identity): Authenticatable
    {
        $this->roles->assertAllowed($identity);

        return $this->sync->inbound(fn () => $this->provision($identity));
    }

    private function provision(VerifiedIdentity $identity): User
    {
        // This application's schema requires email. Core authentication does not.
        if ($identity->email === null || ! filter_var($identity->email, FILTER_VALIDATE_EMAIL)) {
            throw new CognitoException('email_required_by_application');
        }
        try {
            return DB::transaction(function () use ($identity) {
                $link = DB::table('cognito_identities')->where('issuer', $identity->issuer)->where('subject', $identity->subject)->first();
                if ($link) {
                    $query = User::includingDeleted();
                    $query->lockForUpdate();
                    $query->whereKey($link->user_id);
                    $user = $query->first();
                    if (! $user || $user->trashed() || $user->disabled) {
                        throw new CognitoException('local_account_disabled');
                    }
                    $this->profile($user, $identity);
                    $user->save();
                    $this->roles->apply($user, $identity);

                    return $user;
                }
                if (User::includingDeleted()->whereRaw('lower(email) = ?', [strtolower($identity->email)])->exists()) {
                    throw new CognitoException('account_link_required_contact_administrator');
                }
                $user = new User;
                $user->password = Str::random(80); // Hashed once by the model; never a known local password.
                $this->profile($user, $identity);
                $user->save();
                DB::table('cognito_identities')->insert(['issuer' => $identity->issuer, 'subject' => $identity->subject, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
                $this->roles->apply($user, $identity);

                return $user;
            }, 3);
        } catch (QueryException $exception) {
            // A database uniqueness constraint decides concurrent first logins. Retry against the winning identity.
            if (! in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new CognitoException('local_database_failure');
            }

            return DB::transaction(function () use ($identity) {
                $link = DB::table('cognito_identities')->where('issuer', $identity->issuer)->where('subject', $identity->subject)->first();
                if ($link) {
                    $query = User::includingDeleted();
                    $query->lockForUpdate();
                    $user = $query->whereKey($link->user_id)->first();
                    if ($user && ! $user->trashed() && ! $user->disabled && strcasecmp($user->email, $identity->email) === 0) {
                        $this->roles->apply($user, $identity);

                        return $user;
                    }
                }
                throw new CognitoException('account_link_or_email_conflict');
            }, 3);
        }
    }

    private function profile(User $user, VerifiedIdentity $identity): void
    {
        $email = strtolower($identity->email);
        $collision = User::includingDeleted();
        $collision->whereRaw('lower(email) = ?', [$email]);
        if ($user->exists) {
            $collision->whereKeyNot($user->id);
        }
        if ($collision->exists()) {
            throw new CognitoException('account_link_or_email_conflict');
        }
        $user->email = $email;
        $user->email_verified_at = $identity->emailVerified === true ? now() : null;
        $user->name = $identity->name ?? (trim(($identity->givenName ?? '').' '.($identity->familyName ?? '')) ?: ($identity->username ?? 'Cognito user'));
    }
}
