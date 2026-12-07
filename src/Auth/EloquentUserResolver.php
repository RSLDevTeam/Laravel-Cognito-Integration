<?php

namespace RSL\LaravelCognito\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;

final class EloquentUserResolver implements UserResolver
{
    public function __construct(private LocalUsers $users, private Settings $settings, private RoleRules $roles, private SyncContext $sync) {}

    public function resolve(VerifiedIdentity $identity): Authenticatable
    {
        $this->roles->assertAllowed($identity);
        // Handles concurrent first-login uniqueness winners without bypassing profile/role checks.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return $this->sync->inbound(fn () => DB::transaction(fn () => $this->provision($identity), 3));
            } catch (QueryException $e) {
                if (! in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                    throw new CognitoException('local_database_failure');
                }
            }
        }
        throw new CognitoException('account_link_or_email_conflict');
    }

    private function provision(VerifiedIdentity $identity): Model&Authenticatable
    {
        $table = $this->settings->get('provisioning.identity_table');
        $link = DB::table($table)->where('issuer', $identity->issuer)->where('subject', $identity->subject)->first();
        if (! $link && $this->settings->get('provisioning.create_users') !== true) {
            throw new CognitoException('account_link_required');
        }
        $user = $link ? $this->users->query()->whereKey($link->user_id)->lockForUpdate()->first() : $this->users->model();
        if (! $user || ($link && ! $this->users->active($user))) {
            throw new CognitoException('local_account_disabled');
        }
        $email = $identity->claim($this->settings->get('provisioning.claims.email'));
        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new CognitoException('email_required_by_application');
        }
        $email = strtolower($email);
        $column = $this->users->column('email');
        $collision = $this->users->query();
        $collision->whereRaw('lower('.$collision->getQuery()->getGrammar()->wrap($column).') = ?', [$email]);
        if ($user->exists) {
            $collision->whereKeyNot($user->getKey());
        }
        // Never auto-link by email, regardless of verification state.
        if ($collision->exists()) {
            throw new CognitoException('account_link_required');
        }
        $user->setAttribute($column, $email);
        foreach (['name', 'username'] as $field) {
            if ($column = $this->users->column($field)) {
                $value = $identity->claim($this->settings->get('provisioning.claims.'.$field));
                if ($field === 'name' && $this->settings->get('provisioning.claims.name') === 'name' && ($value === null || $value === '')) {
                    $value = trim(($identity->givenName ?? '').' '.($identity->familyName ?? '')) ?: ($identity->username ?? $email);
                }
                if (! is_string($value) || $value === '') {
                    throw new CognitoException('invalid_profile_claim');
                }
                $user->setAttribute($column, $value);
            }
        }
        if ($column = $this->users->column('verified_at')) {
            // Alternate email claims need their own ownership-verification policy in a host resolver.
            $user->setAttribute($column, $this->settings->get('provisioning.claims.email') === 'email' && $identity->emailVerified === true ? now() : null);
        }
        if (! $user->exists) {
            $user->setAttribute($user->getAuthPasswordName(), Hash::make(Str::random(80)));
        }
        $user->save();
        if (! $link) {
            $this->users->link($user, $identity->subject);
        }
        $this->roles->apply($user, $identity);

        return $user;
    }
}
