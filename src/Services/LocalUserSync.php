<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RSL\LaravelCognito\Data\RemoteUser;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class LocalUserSync
{
    public function __construct(private LocalUsers $users, private Settings $settings, private RoleRules $roles) {}

    /** Deterministic, app-private username makes a timed-out create reconcilable without email linking. */
    public function username(Authenticatable $user): string
    {
        $key = config('app.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new CognitoException('application_key_required');
        }

        return 'laravel_'.hash_hmac('sha256', get_class($user).':'.$user->getAuthIdentifier(), $key);
    }

    public function create(Model&Authenticatable $user): RemoteUser
    {
        $admin = app(CognitoAdminService::class);
        $username = $this->username($user);
        $attributes = $this->profile($user);
        // The username is unguessably tied to this application's key + local ID; never adopt an email match.
        $remote = $admin->get($username);
        if ($remote === null) {
            $remote = $admin->create($username, $attributes);
        }
        if (! $remote->enabled || $remote->status === 'EXTERNAL_PROVIDER' || strcasecmp($remote->attributes['email'] ?? '', $attributes['email'] ?? '') !== 0) {
            throw new CognitoException('identity_collision');
        }
        DB::transaction(function () use ($user, $remote) {
            $query = $this->users->query();
            $query->whereKey($user->getKey());
            $query->lockForUpdate();
            $locked = $query->first();
            if (! $locked || ! $this->users->active($locked)) {
                throw new CognitoException('local_account_disabled');
            }
            $existing = $this->users->identity($locked);
            if ($existing && $existing->subject !== ($remote->attributes['sub'] ?? null)) {
                throw new CognitoException('identity_collision');
            }
            $this->users->link($locked, $remote->attributes['sub'] ?? '');
        });

        return $remote;
    }

    private function profile(Model $user): array
    {
        $values = [];
        foreach (['email', 'name'] as $field) {
            if ($column = $this->users->column($field)) {
                $value = $user->getAttribute($column);
                if (! is_string($value) || $value === '') {
                    throw new CognitoException('invalid_local_profile');
                }
                $values[$field] = $value;
            }
        }

        return $values;
    }

    public function sync(string $id, string $kind): void
    {
        app(SyncContext::class)->outbound($id, fn () => $this->perform($id, $kind));
    }

    private function perform(string $id, string $kind): void
    {
        $registration = $kind === 'registration' && $this->settings->get('sync.registration') === true;
        $profile = $kind === 'profile' && $this->settings->get('sync.profile') === true;
        $roleSync = $this->settings->get('sync.roles') === true;
        if (! $registration && ! $profile && ! $roleSync) {
            return;
        }
        $user = $this->users->query()->whereKey($id)->first();
        if (! $user || ! $this->users->active($user)) {
            return;
        }
        $admin = app(CognitoAdminService::class);
        $link = $this->users->identity($user);
        if (! $link) {
            if (! $registration) {
                return;
            }
            $remote = $this->create($user);
        } else {
            $remote = $admin->bySubject($link->subject) ?? throw new CognitoException('linked_identity_missing');
        }
        $values = ($registration || $profile) ? $this->profile($user) : [];
        if ($roleSync) {
            $remoteRoles = [];
            $currentRoles = $this->roles->adapter()->roles($user);
            foreach ($this->settings->get('roles.map', []) as $remoteRole => $localRoles) {
                if (array_intersect((array) $localRoles, $currentRoles) !== []) {
                    $remoteRoles[] = $remoteRole;
                }
            }
            $values[$this->settings->get('sync.role_attribute')] = implode(',', $remoteRoles);
        }
        if ($values !== []) {
            $admin->update($remote->username, $values);
        }
    }
}
