<?php

namespace RSL\LaravelCognito\Services;

use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;

final class RoleSetup
{
    public function path(): string
    {
        return storage_path('app/cognito/role-mapping.json');
    }

    public function version(): string
    {
        return (InstalledVersions::isInstalled('rsl/laravel-cognito')
            ? InstalledVersions::getPrettyVersion('rsl/laravel-cognito').':'.InstalledVersions::getReference('rsl/laravel-cognito')
            : 'development').':'.hash_file('sha256', __DIR__.'/../../database/seeders/RoleSeeder.php');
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

    public function save(array $map, ?array $sync = null): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($this->path()), 0700);
        $document = ['version' => $this->version(), 'revision' => bin2hex(random_bytes(16)), 'map' => $map];
        $sync ??= $this->saved()['sync_settings'] ?? null;
        if ($sync !== null) {
            $document['sync_settings'] = $sync;
        }
        $files->replace($this->path(), json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), 0600);
    }

    public function localRoles(): array
    {
        $model = config('permission.models.role');
        if (! is_string($model) || ! $this->rolesReady()) {
            return [];
        }

        return $model::where('guard_name', config('cognito.guard'))->orderBy('name')->pluck('name')->all();
    }

    public function rolesReady(): bool
    {
        return Schema::hasTable(config('permission.table_names.roles', 'roles'));
    }

    public function mappableRoles(): array
    {
        $protected = array_map('mb_strtolower', $this->protectedRoles());

        return array_values(array_filter($this->localRoles(), fn (string $name) => ! in_array(mb_strtolower($name), $protected, true)));
    }

    public function protectedRoles(): array
    {
        return array_unique(array_merge(['admin', 'super_admin', 'administrator'], config('cognito.roles.preserve', [])));
    }
}
