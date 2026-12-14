<?php

namespace RSL\LaravelCognito\Database\Seeders;

use Illuminate\Database\Seeder;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;
use RuntimeException;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

final class CognitoSettingsPermissionSeeder extends Seeder
{
    public function run(Settings $settings, LocalUsers $users, PermissionRegistrar $registrar, SyncContext $sync): void
    {
        $permissionModel = config('permission.models.permission');
        $roleModel = config('permission.models.role');
        if (! is_string($permissionModel) || ! is_a($permissionModel, Permission::class, true)
            || ! is_string($roleModel) || ! is_a($roleModel, Role::class, true)) {
            throw new RuntimeException('Configure Spatie permissions before running this seeder.');
        }

        $registrar->forgetCachedPermissions();
        $guard = $settings->get('guard');
        $administrator = $roleModel::findOrCreate('administrator', $guard);
        $permissions = [
            $permissionModel::findOrCreate('cognito-manage-settings', $guard),
            $permissionModel::findOrCreate('cognito-manage-role-setup', $guard),
        ];
        if ($this->command->option('no-interaction')) {
            return;
        }
        $email = strtolower(trim((string) $this->command->ask('Existing local account email for Cognito administration (leave blank to seed the role and permissions only)')));
        if ($email === '') {
            return;
        }

        $column = $users->column('email');
        if ($column === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Enter a valid email for an existing local account.');
        }

        $query = $users->query();
        $column = $query->getQuery()->getGrammar()->wrap($column);
        $query->whereRaw('lower('.$column.') = ?', [$email])->limit(2);
        $matches = $query->get();
        $user = $matches->first();
        if ($matches->count() !== 1 || $user === null || ! $users->active($user)
            || ! in_array(HasRoles::class, class_uses_recursive($user), true)
            || ! method_exists($user, 'assignRole') || ! method_exists($user, 'givePermissionTo')) {
            throw new RuntimeException('The email must match one active local account that supports Spatie permissions.');
        }

        // Bootstrap only the chosen local account, even when the same role is mapped from Cognito.
        $sync->inbound(fn () => $user->getConnection()->transaction(function () use ($user, $administrator, $permissions): void {
            $user->assignRole($administrator);
            $user->givePermissionTo($permissions);
        }));
        $this->command->info('Granted the local administrator role and Cognito setup access to the selected account.');
    }
}
