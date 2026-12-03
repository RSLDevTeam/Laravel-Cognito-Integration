<?php

namespace RSL\LaravelCognito\Console;

use Illuminate\Console\Command;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\RolePreparation;
use RSL\LaravelCognito\Services\RoleSetupLink;

final class SetupCommand extends Command
{
    protected $signature = 'cognito:setup {--roles : Prepare Spatie even before role mapping is enabled} {--no-link : Retain the current installer access while preparing files} {--no-seeder : Skip publishing the optional role seeder}';

    protected $description = 'Prepare Cognito integration and add Spatie HasRoles to the host model when roles are enabled';

    public function handle(RolePreparation $roles): int
    {
        if (! $this->option('roles') && config('cognito.roles.adapter') !== SpatieRoleAdapter::class) {
            $this->info('The custom role adapter is retained. Run php artisan migrate for package tables.');

            return self::SUCCESS;
        }
        if (config('cognito.roles.enabled') || config('cognito.sync.roles') || $this->option('roles')) {
            try {
                $prepared = $roles->prepare();
            } catch (CognitoException $e) {
                if ($e->reason !== 'permission_migration_requires_custom_keys') {
                    throw $e;
                }
                $this->error('Prepare a Spatie migration for your UUID/ULID model before running setup.');

                return self::FAILURE;
            }
            if (! $this->option('no-seeder')) {
                $this->call('vendor:publish', ['--provider' => CognitoServiceProvider::class, '--tag' => 'cognito-seeders']);
            }
            $this->info($prepared['modelChanged'] ? 'Added Spatie HasRoles to the host user model.' : 'The host model already supports Spatie roles.');
        }
        $this->info('Run php artisan migrate, then restart workers. Sync uses the cognito queue.');
        if (! $this->option('no-link') && config('cognito.routes.enabled') && config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams')) {
            $links = app(RoleSetupLink::class);
            $links->issuePrivate();
            $this->info('Temporary role setup link saved privately. Open once within 30 minutes. Saving the role mapping ends access.');
            $this->line($links->privateLinkPath());
        }

        return self::SUCCESS;
    }
}
