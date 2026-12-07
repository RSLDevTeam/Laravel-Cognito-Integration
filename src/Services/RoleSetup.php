<?php

namespace RSL\LaravelCognito\Services;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RoleSetup
{
    public const HOME_REDIRECT_FLASH = 'cognito.role_setup_saved';

    public static function allowsGuestSetup(): bool
    {
        return app()->isLocal() && config('cognito.setup.public_access') === true;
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

    public function save(array $map, ?array $sync = null, ?array $localUrls = null): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($this->path()), 0700);
        $document = ['version' => $this->version(), 'revision' => bin2hex(random_bytes(16)), 'map' => $map];
        $previous = $this->saved();
        $sync ??= $previous['sync_settings'] ?? null;
        if ($sync !== null) {
            $document['sync_settings'] = $sync;
        }
        $localUrls ??= $previous['local_urls'] ?? [];
        if ($localUrls !== []) {
            $document['local_urls'] = $localUrls;
        }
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
