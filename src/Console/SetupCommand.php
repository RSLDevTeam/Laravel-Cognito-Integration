<?php

namespace RSL\LaravelCognito\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\RoleModelSetup;
use Spatie\Permission\PermissionServiceProvider;

final class SetupCommand extends Command
{
    protected $signature = 'cognito:setup {--roles : Prepare Spatie even before role mapping is enabled}';

    protected $description = 'Prepare Cognito integration and add Spatie HasRoles to the host model when roles are enabled';

    public function handle(LocalUsers $users, RoleModelSetup $models): int
    {
        if (! $this->option('roles') && config('cognito.roles.adapter') !== SpatieRoleAdapter::class) {
            $this->info('The custom role adapter is retained. Run php artisan migrate for package tables.');

            return self::SUCCESS;
        }
        if (config('cognito.roles.enabled') || config('cognito.sync.roles') || $this->option('roles')) {
            $model = $users->model();
            $tablesExist = Schema::hasTable(config('permission.table_names.roles', 'roles'))
                && Schema::hasTable(config('permission.table_names.model_has_roles', 'model_has_roles'))
                && Schema::hasTable(config('permission.table_names.permissions', 'permissions'));
            if (! $tablesExist && $model->getKeyType() !== 'int') {
                $this->error('Prepare a Spatie migration for your UUID/ULID model before running setup.');

                return self::FAILURE;
            }
            $this->call('vendor:publish', ['--provider' => PermissionServiceProvider::class, '--tag' => 'permission-config']);
            if (! $tablesExist) {
                $this->call('vendor:publish', ['--provider' => PermissionServiceProvider::class, '--tag' => 'permission-migrations']);
            }
            $changed = $models->install(get_class($model));
            $this->info($changed ? 'Added Spatie HasRoles to the host user model.' : 'The host model already supports Spatie roles.');
        }
        $this->info('Run php artisan migrate, then restart workers. Sync uses the cognito queue.');

        return self::SUCCESS;
    }
}
