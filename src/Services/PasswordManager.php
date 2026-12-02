<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RSL\LaravelCognito\Contracts\LegacyIdentityAuthorizer;
use RSL\LaravelCognito\Data\RemoteUser;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class PasswordManager
{
    public function __construct(private LocalUsers $users, private Settings $settings) {}

    public function set(Authenticatable $authenticated, #[\SensitiveParameter] string $password): void
    {
        $admin = app(CognitoAdminService::class);
        // Always reload the configured user; browser fields never select the remote account.
        $user = $this->users->query()->whereKey($authenticated->getAuthIdentifier())->first();
        if (! $user || get_class($user) !== get_class($authenticated) || ! $this->users->active($user)) {
            throw new CognitoException('local_account_disabled');
        }
        $link = $this->users->identity($user);
        if ($link) {
            $remote = $admin->bySubject($link->subject) ?? throw new CognitoException('linked_identity_missing');
        } else {
            $remote = $this->legacy($user);
        }
        if (! $remote->enabled || $remote->status === 'EXTERNAL_PROVIDER') {
            throw new CognitoException('password_action_denied');
        }
        // AWS enforces the actual pool password/history policy; no local password is changed.
        $admin->setPermanentPassword($remote->username, $password, $remote->attributes['sub'] ?? throw new CognitoException('invalid_remote_subject'));
    }

    private function legacy(Model&Authenticatable $user): RemoteUser
    {
        $class = $this->settings->get('password.legacy_authorizer');
        if ($this->settings->get('password.legacy') !== true || ! is_string($class) || ! is_a($class, LegacyIdentityAuthorizer::class, true)) {
            throw new CognitoException('legacy_ownership_required');
        }
        $admin = app(CognitoAdminService::class);
        $email = (string) $user->getAttribute($this->users->column('email'));
        $usernameColumn = $this->users->column('username');
        $candidate = $usernameColumn ? $admin->usernameOrEmail((string) $user->getAttribute($usernameColumn), $email) : null;
        if (! $usernameColumn) {
            $matches = $admin->byEmail($email);
            if (count($matches) > 1) {
                throw new CognitoException('ambiguous_identity');
            }
            $candidate = $matches[0] ?? null;
        }
        app($class)->authorize($user, $candidate);
        if ($candidate === null) {
            return app(LocalUserSync::class)->create($user);
        }
        // Explicit host proof above is mandatory even for a verified email match.
        if (! $candidate->enabled || $candidate->status === 'EXTERNAL_PROVIDER') {
            throw new CognitoException('password_action_denied');
        }
        DB::transaction(function () use ($user, $candidate) {
            $this->users->query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $existing = $this->users->identity($user);
            if ($existing && $existing->subject !== ($candidate->attributes['sub'] ?? null)) {
                throw new CognitoException('identity_collision');
            }
            $this->users->link($user, $candidate->attributes['sub'] ?? '');
        });

        return $candidate;
    }
}
