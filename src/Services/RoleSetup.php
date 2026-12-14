<?php

namespace RSL\LaravelCognito\Services;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RuntimeException;
use Spatie\Permission\Traits\HasRoles;

final class RoleSetup
{
    public const HOME_REDIRECT_FLASH = 'cognito.role_setup_saved';

    public static function allowsGuestSetup(): bool
    {
        return app()->isLocal() && config('cognito.setup.public_access') === true;
    }

    public function supportsBrowserRoles(): bool
    {
        return config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams');
    }

    public function highestRole(): ?string
    {
        return $this->saved()['highest_role'] ?? null;
    }

    public function canManage(?Authenticatable $user, bool $allowGuest = true): bool
    {
        $highest = $this->highestRole();
        if ($highest !== null) {
            return in_array($highest, $this->heldRoles($user), true);
        }

        return ($allowGuest && self::allowsGuestSetup()) || ($user && Gate::forUser($user)->allows('cognito-manage-role-setup'));
    }

    private function heldRoles(?Authenticatable $user): array
    {
        if (! $user instanceof Model || ! $user->exists || ! in_array(HasRoles::class, class_uses_recursive($user), true)
            || ! $this->supportsBrowserRoles() || ! $this->rolesReady()
            || ! Schema::hasTable(config('permission.table_names.model_has_roles', 'model_has_roles'))) {
            return [];
        }

        return app(SpatieRoleAdapter::class)->roles($user);
    }

    public function choices(?Authenticatable $user): array
    {
        return [
            'defaultRole' => $this->saved()['default_role'] ?? '',
            'defaultRoles' => $this->mappableRoles(),
            'highestRole' => $this->highestRole(),
            'highestRoles' => $this->heldRoles($user),
        ];
    }

    public function validateChoices(array $input, ?Authenticatable $user, array $map): array
    {
        $saved = $this->saved();
        $heldRoles = $this->heldRoles($user);
        $choices = Validator::make($input, [
            'default_role' => ['sometimes', 'nullable', 'string', Rule::in($this->mappableRoles())],
            'highest_role' => ['sometimes', $heldRoles !== [] || isset($saved['highest_role']) ? 'required' : 'nullable', 'string', Rule::in($heldRoles)],
        ])->validate();
        $choices = array_map(fn ($value) => $value === '' ? null : $value, $choices);
        $highest = $choices['highest_role'] ?? $saved['highest_role'] ?? null;
        $default = array_key_exists('default_role', $choices) ? $choices['default_role'] : ($saved['default_role'] ?? null);
        if ($highest !== null) {
            $previousMap = $saved['map'] ?? config('cognito.roles.map', []);
            foreach ([[$default, $saved['default_role'] ?? null], ...array_values($map), ...array_values($previousMap)] as $targets) {
                foreach ((array) $targets as $role) {
                    if (is_string($role) && mb_strtolower($role) === mb_strtolower($highest)) {
                        throw ValidationException::withMessages(['highest_role' => 'Choose a highest role that is assigned locally and is separate from the default role and Cognito mappings.']);
                    }
                }
            }
        }

        return $choices;
    }

    public function path(): string
    {
        return storage_path('app/cognito/role-mapping.json');
    }

    public function version(): string
    {
        return InstalledVersions::isInstalled('rsl/laravel-cognito')
            ? InstalledVersions::getPrettyVersion('rsl/laravel-cognito').':'.InstalledVersions::getReference('rsl/laravel-cognito')
            : 'development';
    }

    public function saved(): ?array
    {
        if (! is_file($this->path())) {
            return null;
        }

        return json_decode(file_get_contents($this->path()), true, 512, JSON_THROW_ON_ERROR);
    }

    public function pending(): bool
    {
        return ($this->saved()['version'] ?? null) !== $this->version();
    }

    /** Serialize settings updates so that overlapping saves retain the latest credentials. */
    public function synchronized(Closure $callback): mixed
    {
        $path = $this->path();
        (new Filesystem)->ensureDirectoryExists(dirname($path), 0700);
        $lock = fopen($path.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the role setup lock.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot acquire the role setup lock.');
            }

            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function prepareLocalUrls(array $input, Settings $settings): array
    {
        $urls = $this->saved()['local_urls'] ?? [];
        $prefix = config('cognito.routes.name_prefix');
        foreach (['callback_uri' => 'callback', 'logout_uri' => 'signed-out'] as $key => $route) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $url = $input[$key];
            if ($url === null || $url === '') {
                unset($urls[$key]);

                continue;
            }
            if ($url === $settings->get($key)) {
                continue;
            }
            $path = route($prefix.$route, [], false);
            $scheme = $settings->get('allow_local_http') === true ? 'https?' : 'https';
            $pattern = '#\A'.$scheme.'://(?:localhost|127\.0\.0\.1)(?::[1-9][0-9]{0,4})?'.preg_quote($path, '#').'\z#';
            if (! preg_match($pattern, $url) || parse_url($url) === false) {
                throw ValidationException::withMessages(['local_urls.'.$key => 'Use a localhost or 127.0.0.1 URL ending in '.$path.'. HTTP requires local HTTP to be enabled.']);
            }
            $urls[$key] = $url;
        }

        return $urls;
    }

    public function save(array $map, ?array $sync = null, ?array $localUrls = null, ?string $roleClaim = null, array $choices = [], ?array $syncExclusions = null): void
    {
        $previous = $this->saved();
        $document = ['version' => $this->version(), 'map' => $map];
        $syncExclusions = array_values(array_intersect($syncExclusions ?? $previous['role_sync_exclusions'] ?? [], array_keys($map)));
        if ($syncExclusions !== []) {
            $document['role_sync_exclusions'] = $syncExclusions;
        }
        $roleClaim ??= $previous['role_claim'] ?? '';
        if ($roleClaim !== '') {
            $document['role_claim'] = $roleClaim;
        }
        $sync ??= $previous['sync_settings'] ?? null;
        if ($sync !== null) {
            $document['sync_settings'] = $sync;
        }
        $localUrls ??= $previous['local_urls'] ?? [];
        if ($localUrls !== []) {
            $document['local_urls'] = $localUrls;
        }
        $this->write($document + array_intersect_key($previous ?? [], ['default_role' => true, 'highest_role' => true]), $choices);
    }

    public function saveChoices(array $choices): void
    {
        $this->write($this->saved() ?? [], $choices);
    }

    private function write(array $document, array $choices): void
    {
        $document = array_filter(array_replace($document, $choices), fn ($value) => $value !== null);
        $document['revision'] = bin2hex(random_bytes(16));
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($this->path()), 0700);
        $files->replace($this->path(), json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), 0600);
    }

    public function localRoles(?string $guard = null): array
    {
        $model = config('permission.models.role');
        if (! is_string($model) || ! $this->rolesReady()) {
            return [];
        }

        $query = $model::query()->orderBy('name');
        if ($guard !== null) {
            $query->where('guard_name', $guard);
        }

        return $query->pluck('name')->uniqueStrict()->values()->all();
    }

    public function rolesReady(): bool
    {
        return Schema::hasTable(config('permission.table_names.roles', 'roles'));
    }

    public function mappableRoles(): array
    {
        $guard = config('cognito.guard');
        if (! is_string($guard)) {
            return [];
        }

        $rules = app(RoleRules::class);

        return array_values(array_filter($this->localRoles($guard), fn (string $name) => ! $rules->isProtected($name)));
    }

    public function protectedRoles(): array
    {
        return app(RoleRules::class)->protectedRoles();
    }
}
