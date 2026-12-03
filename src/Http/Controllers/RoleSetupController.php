<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\SyncSetup;
use RSL\LaravelCognito\Services\WebsiteMigrations;
use Throwable;

final class RoleSetupController
{
    public function show(Request $request, RoleSetup $setup): mixed
    {
        $map = $setup->saved()['map'] ?? config('cognito.roles.map', []);
        $sources = array_values(array_unique(array_merge([
            'instructor', 'provisional_instructor', 'parent', 'learner', 'group_leader',
            'contributor', 'editor', 'author', 'administrator', 'examiner', 'shop_manager', 'subscriber',
        ], array_keys($map))));

        return response()->view('cognito::role-setup', [
            'map' => $map, 'sources' => $sources,
            'roles' => array_values(array_diff($setup->localRoles(), $setup->protectedRoles())),
            'pending' => $setup->pending(),
            'sync' => app(SyncSetup::class)->form(),
            'hasCredentials' => ! empty(app(SyncSetup::class)->options()['credentials']),
            'migrationPlan' => app(WebsiteMigrations::class)->plan(),
        ])->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request): mixed
    {
        $code = Artisan::call('vendor:publish', ['--provider' => CognitoServiceProvider::class, '--tag' => 'cognito-seeders']);
        abort_unless($code === 0, 500, 'The role seeder could not be published.');

        return back()->with('status', 'Role seeder published. Existing files were preserved.');
    }

    public function prepare(): mixed
    {
        try {
            $code = Artisan::call('cognito:setup', ['--roles' => true, '--no-link' => true]);
        } catch (Throwable) {
            return back()->withErrors(['setup' => 'Role support could not be prepared. Check that the application user model and database directories are writable and compatible with standard Spatie roles.']);
        }
        if ($code !== 0) {
            return back()->withErrors(['setup' => 'Role support needs application-specific preparation. UUID/ULID users require a matching permission migration.']);
        }

        return back()->with('status', 'Role support prepared. Review the pending migrations below, then run them.');
    }

    public function migrate(Request $request, WebsiteMigrations $migrations): mixed
    {
        $data = $request->validate(['migration_plan' => ['required', 'string', 'size:64']]);
        $plan = $migrations->plan();
        if (! hash_equals($plan['fingerprint'], $data['migration_plan'])) {
            return back()->withErrors(['migrations' => 'Pending migrations changed. Review the updated list and try again.']);
        }
        if ($plan['files'] === []) {
            return back()->with('status', 'All migrations are already applied.');
        }
        try {
            $code = Artisan::call('migrate', ['--path' => array_values($plan['files']), '--realpath' => true, '--force' => true]);
        } catch (Throwable) {
            return back()->withErrors(['migrations' => 'Migration failed. Some earlier changes may have completed. Review the refreshed list before retrying.']);
        }
        if ($code !== 0) {
            return back()->withErrors(['migrations' => 'Migrations did not finish successfully. Review the refreshed list before retrying.']);
        }

        return back()->with('status', 'The reviewed migrations have been applied. You can now seed roles.');
    }

    public function seed(Request $request): mixed
    {
        abort_unless(is_file(database_path('seeders/RoleSeeder.php')), 422, 'Publish the role seeder first.');
        abort_unless(Schema::hasTable(config('permission.table_names.roles', 'roles')), 422, 'Run the permission migrations first.');
        require_once database_path('seeders/RoleSeeder.php');
        $code = Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RoleSeeder', '--force' => true]);
        abort_unless($code === 0, 500, 'Roles could not be seeded.');

        return back()->with('status', 'Roles seeded. No users were assigned roles.');
    }

    public function save(Request $request, RoleSetup $setup): mixed
    {
        $keys = $request->only(['aws_access_key', 'aws_secret_key']);
        $request->replace($request->except(['aws_access_key', 'aws_secret_key']));
        $request->query->remove('aws_access_key');
        $request->query->remove('aws_secret_key');
        $sync = $request->has('sync') ? app(SyncSetup::class)->prepare((array) $request->input('sync'), $keys) : null;
        $data = $request->validate([
            'mappings' => ['present', 'array', 'max:100'],
            'mappings.*' => ['array:source,targets'],
            'mappings.*.source' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9_:-]+$/D'],
            'mappings.*.targets' => ['sometimes', 'array', 'max:100'],
            'mappings.*.targets.*' => ['string', Rule::in(array_diff($setup->localRoles(), $setup->protectedRoles()))],
        ]);
        $map = [];
        foreach ($data['mappings'] as $row) {
            $targets = array_values(array_unique($row['targets'] ?? []));
            if ($targets !== []) {
                Validator::make($row, ['source' => ['required']])->validate();
                $map[$row['source']] = array_values(array_unique(array_merge($map[$row['source']] ?? [], $targets)));
            }
        }
        $setup->save($map, $sync);
        $request->attributes->set('cognito.role_mapping_saved', true);
        if ($request->attributes->get('cognito.temporary_role_setup') === true) {
            return response()->view('cognito::role-setup-complete');
        }

        return back()->with('status', 'Cognito settings and role mapping saved. They apply to future events and sign-ins; existing users were not changed.');
    }
}
