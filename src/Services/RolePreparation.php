<?php

namespace RSL\LaravelCognito\Services;

use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\Exceptions\CognitoException;
use Spatie\Permission\Traits\HasRoles;

final class RolePreparation
{
    public function __construct(private LocalUsers $users, private RoleModelSetup $models, private Filesystem $files) {}

    public function ready(): bool
    {
        if (! $this->permissionTablesExist()) {
            return false;
        }
        try {
            return in_array(HasRoles::class, class_uses_recursive($this->users->modelClass()), true);
        } catch (CognitoException) {
            return false;
        }
    }

    /** @return array{modelChanged: bool, migration: array<string, string>} */
    public function prepare(): array
    {
        $model = $this->users->model();
        $directory = database_path('migrations');
        $existing = $this->files->glob($directory.'/*_create_permission_tables.php');
        $needsMigration = ! $existing && ! $this->permissionTablesExist();
        if ($needsMigration && $model->getKeyType() !== 'int') {
            throw new CognitoException('permission_migration_requires_custom_keys');
        }

        $changed = $this->models->install(get_class($model));
        $package = InstalledVersions::getInstallPath('spatie/laravel-permission');
        if ($package === null) {
            throw new CognitoException('permission_package_missing');
        }
        $this->publish($package.'/config/permission.php', config_path('permission.php'));
        $migration = [];
        if ($needsMigration) {
            $name = now()->format('Y_m_d_His').'_create_permission_tables';
            $source = $package.'/database/migrations/create_permission_tables.php.stub';
            $hash = hash_file('sha256', $source);
            if ($hash === false) {
                throw new CognitoException('permission_files_not_writable');
            }
            $this->publish($source, $directory.'/'.$name.'.php');
            $migration[$name] = $hash;
        }

        return ['modelChanged' => $changed, 'migration' => $migration];
    }

    private function permissionTablesExist(): bool
    {
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            if (! Schema::hasTable(config('permission.table_names.'.$table, $table))) {
                return false;
            }
        }

        return true;
    }

    private function publish(string $source, string $destination): void
    {
        if (is_file($destination)) {
            return;
        }
        $this->files->ensureDirectoryExists(dirname($destination));
        if (! $this->files->copy($source, $destination)) {
            throw new CognitoException('permission_files_not_writable');
        }
    }
}
