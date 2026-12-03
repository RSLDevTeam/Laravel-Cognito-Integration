<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SyncSetup
{
    public function options(): array
    {
        return app(RoleSetup::class)->saved()['sync_settings'] ?? [];
    }

    public function form(): array
    {
        $settings = app(Settings::class);

        return array_merge([
            'enabled' => config('cognito.sync.registration') || config('cognito.sync.profile') || config('cognito.sync.roles'),
            'region' => $settings->get('region'), 'pool_id' => $settings->get('pool_id'),
            'registration' => $settings->get('sync.registration'), 'profile' => $settings->get('sync.profile'),
            'roles' => $settings->get('sync.roles'), 'role_attribute' => $settings->get('sync.role_attribute', 'custom:user_role'),
            'execution' => ($this->options() !== [] || config('cognito.sync.registration') || config('cognito.sync.profile') || config('cognito.sync.roles')) ? 'queue' : 'request',
        ], array_diff_key($this->options(), ['credentials' => true]));
    }

    public function prepare(array $input, #[\SensitiveParameter] array $keys): array
    {
        $data = Validator::make($input, [
            'enabled' => ['required', 'boolean'],
            'region' => ['nullable', 'required_if:enabled,1,true', 'string', 'max:64', 'regex:/^(?:us|eu|ap|sa|ca|me|af|il|mx|cn)-(?:[a-z]+-)?[a-z]+-\d$/D', 'not_regex:/^us-(?:gov|iso)/'],
            'pool_id' => ['nullable', 'required_if:enabled,1,true', 'string', 'max:128', 'regex:/^[a-z0-9-]+_[a-zA-Z0-9]{1,64}$/D'],
            'registration' => ['sometimes', 'boolean'], 'profile' => ['sometimes', 'boolean'], 'roles' => ['sometimes', 'boolean'],
            'role_attribute' => ['required', 'string', 'max:128', 'regex:/^custom:[A-Za-z0-9_]+$/D'],
            'clear_credentials' => ['sometimes', 'boolean'],
            'execution' => ['sometimes', 'in:request,queue'],
        ])->validate();
        if (! empty($data['pool_id']) && ! str_starts_with($data['pool_id'], ($data['region'] ?? '').'_')) {
            throw ValidationException::withMessages(['sync.pool_id' => 'The user pool ID must belong to the selected AWS region.']);
        }
        $access = $keys['aws_access_key'] ?? null;
        $secret = $keys['aws_secret_key'] ?? null;
        $provided = ($access !== null && $access !== '') || ($secret !== null && $secret !== '');
        if ($provided && (! is_string($access) || ! preg_match('/^[A-Za-z0-9]{16,128}$/D', $access)
            || ! is_string($secret) || ! preg_match('/^\S{16,256}$/D', $secret))) {
            throw ValidationException::withMessages(['aws_credentials' => 'Enter both a valid access key and secret key to replace the saved credentials.']);
        }
        if ($provided && ! empty($data['clear_credentials'])) {
            throw ValidationException::withMessages(['aws_credentials' => 'Choose either replacement keys or removal of saved keys.']);
        }
        $encrypted = $this->options()['credentials'] ?? null;
        if (! empty($data['clear_credentials'])) {
            $encrypted = null;
        } elseif ($provided) {
            $encrypted = Crypt::encryptString(json_encode(['key' => $access, 'secret' => $secret], JSON_THROW_ON_ERROR));
        }

        return [
            'enabled' => (bool) $data['enabled'], 'region' => $data['region'] ?? null, 'pool_id' => $data['pool_id'] ?? null,
            'registration' => (bool) ($data['registration'] ?? false), 'profile' => (bool) ($data['profile'] ?? false),
            'roles' => (bool) ($data['roles'] ?? false), 'role_attribute' => $data['role_attribute'], 'credentials' => $encrypted,
            'execution' => $data['execution'] ?? $this->options()['execution'] ?? 'queue',
        ];
    }

    public function credentials(): ?array
    {
        $encrypted = $this->options()['credentials'] ?? null;

        return $encrypted === null ? null : json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
    }

    public function overrides(): array
    {
        $options = $this->options();
        if ($options === []) {
            return [];
        }
        $registration = $options['enabled'] && $options['registration'];
        $profile = $options['enabled'] && $options['profile'];
        $roles = $options['enabled'] && $options['roles'];
        $active = $registration || $profile || $roles;

        return array_filter(['region' => $options['region'], 'pool_id' => $options['pool_id']], fn ($v) => $v !== null && $v !== '') + [
            'sync.registration' => $registration, 'sync.profile' => $profile, 'sync.roles' => $roles,
            'sync.role_attribute' => $options['role_attribute'],
            'sync.execution' => $options['execution'] ?? 'queue',
            'admin.enabled' => $active || config('cognito.admin.enabled', false),
            'admin.features.create' => $registration || config('cognito.admin.features.create', false),
            'admin.features.update' => $active || config('cognito.admin.features.update', false),
            'admin.create_attributes' => array_values(array_unique(array_merge(config('cognito.admin.create_attributes', []), $registration ? ['email', 'name'] : []))),
            'admin.update_attributes' => array_values(array_unique(array_merge(config('cognito.admin.update_attributes', []), ($registration || $profile) ? ['email', 'name'] : [], $roles ? [$options['role_attribute']] : []))),
        ];
    }
}
