<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\RolePreparation;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\SyncSetup;
use RSL\LaravelCognito\Services\WebsiteMigrations;
use Throwable;

final class RoleSetupController
{
    public function show(Request $request, RoleSetup $setup, WebsiteMigrations $migrations, RolePreparation $preparation): mixed
    {
        $map = $setup->saved()['map'] ?? config('cognito.roles.map', []);
        $mappingRows = [];
        foreach ($map as $source => $targets) {
            $mappingRows[] = ['source' => (string) $source, 'targets' => (array) $targets];
        }
        $oldRows = $request->old('mappings');
        if ($oldRows !== null) {
            $mappingRows = is_array($oldRows) ? array_slice(array_values($oldRows), 0, 100) : [];
            $mappingRows = array_values(array_filter($mappingRows, fn ($row) => is_array($row) && is_string($row['source'] ?? null)));
        }

        $migrationPlan = $migrations->plan();

        return response()->view('cognito::role-setup', [
            'mappingRows' => $mappingRows,
            'roles' => $setup->mappableRoles(),
            'rolesReady' => $setup->rolesReady(),
            'pending' => $setup->pending(),
            'sync' => app(SyncSetup::class)->form(),
            'hasCredentials' => ! empty(app(SyncSetup::class)->options()['credentials']),
            'migrationPlan' => $migrationPlan,
            'databaseReady' => $migrationPlan['files'] === [] && $preparation->ready(),
        ])->header('Cache-Control', 'no-store');
    }

    public function createRole(Request $request, RoleSetup $setup): mixed
    {
        abort_unless($setup->rolesReady(), 422, 'Run the permission migrations first.');
        $data = $request->validate(['name' => ['required', 'string', 'max:128', 'regex:/^[\\pL\\pN][\\pL\\pN ._:-]*$/uD']]);
        $protected = array_map('mb_strtolower', $setup->protectedRoles());
        if (in_array(mb_strtolower($data['name']), $protected, true)) {
            throw ValidationException::withMessages(['name' => 'Choose a name that is not reserved for privileged roles.']);
        }
        $model = config('permission.models.role');
        $role = $model::findOrCreate($data['name'], config('cognito.guard'));
        if (in_array(mb_strtolower($role->name), $protected, true)) {
            throw ValidationException::withMessages(['name' => 'This role name is reserved.']);
        }

        return response()->json(['name' => $role->name]);
    }

    public function publish(Request $request): mixed
    {
        $code = Artisan::call('vendor:publish', ['--provider' => CognitoServiceProvider::class, '--tag' => 'cognito-seeders']);
        abort_unless($code === 0, 500, 'The role seeder could not be published.');

        return back()->with('status', 'Role seeder published. Existing files were preserved.');
    }

    public function prepare(RolePreparation $roles): mixed
    {
        try {
            $roles->prepare();
        } catch (Throwable $e) {
            return $this->preparationError($e);
        }

        return back()->with('status', 'Role support prepared. Review the pending migrations below, then run them.');
    }

    private function preparationError(Throwable $e): mixed
    {
        $reason = $e instanceof CognitoException ? $e->reason : null;
        Log::warning('Cognito role preparation failed.', ['reason' => $reason, 'exception_type' => get_class($e)]);

        return back()->withErrors(['setup' => match ($reason) {
            'permission_migration_requires_custom_keys' => 'Publish a permission migration compatible with your UUID or ULID user IDs.',
            'existing_role_api_requires_custom_adapter' => 'The user model already defines role methods or properties. Configure a compatible role adapter.',
            'host_user_model_not_editable' => 'The setup could not add Spatie HasRoles. Add the trait to your user model or make the model file writable.',
            'permission_files_not_writable' => 'The setup could not publish the Spatie permission files. Check the config and migration directories.',
            default => 'Role support could not be prepared. Check the application log for the failure type.',
        }]);
    }

    public function initialize(Request $request, WebsiteMigrations $migrations, RolePreparation $roles): mixed
    {
        $data = $request->validate(['migration_plan' => ['required', 'string', 'size:64']]);
        $reviewed = $migrations->plan();
        if (! hash_equals($reviewed['fingerprint'], $data['migration_plan'])) {
            return back()->withErrors(['migrations' => 'Pending migrations changed. Review the updated list and try again.']);
        }
        try {
            $published = $roles->prepare()['migration'];
        } catch (Throwable $e) {
            return $this->preparationError($e);
        }
        $prepared = $migrations->plan();
        foreach ($reviewed['hashes'] as $name => $hash) {
            if (($prepared['hashes'][$name] ?? null) !== $hash) {
                return back()->withErrors(['migrations' => 'Pending migrations changed during preparation. Review the updated list and try again.']);
            }
        }
        foreach (array_diff_key($prepared['hashes'], $reviewed['hashes']) as $name => $hash) {
            if (($published[$name] ?? null) !== $hash || dirname($prepared['files'][$name]) !== database_path('migrations')) {
                return back()->withErrors(['migrations' => 'Additional migrations appeared during preparation. Review the updated list and try again.']);
            }
        }

        $error = $this->migrateFiles($prepared);
        if ($error !== null) {
            return back()->withErrors(['migrations' => $error]);
        }

        return back()->with('status', 'Database setup complete. Select or create a role in '.config('app.name').'.');
    }

    public function migrate(Request $request, WebsiteMigrations $migrations): mixed
    {
        $data = $request->validate(['migration_plan' => ['required', 'string', 'size:64']]);
        $plan = $migrations->plan();
        if (! hash_equals($plan['fingerprint'], $data['migration_plan'])) {
            return back()->withErrors(['migrations' => 'Pending migrations changed. Review the updated list and try again.']);
        }

        return $this->applyMigrations($plan);
    }

    private function applyMigrations(array $plan): mixed
    {
        $error = $this->migrateFiles($plan);
        if ($error !== null) {
            return back()->withErrors(['migrations' => $error]);
        }

        return back()->with('status', 'The reviewed migrations have been applied.');
    }

    private function migrateFiles(array $plan): ?string
    {
        if ($plan['files'] === []) {
            return null;
        }
        try {
            $code = Artisan::call('migrate', ['--path' => array_values($plan['files']), '--realpath' => true, '--force' => true]);
        } catch (Throwable) {
            return 'Migration failed. Some earlier changes may have completed. Review the refreshed list before retrying.';
        }
        if ($code !== 0) {
            return 'Migrations did not finish successfully. Review the refreshed list before retrying.';
        }

        return null;
    }

    public function seed(Request $request): mixed
    {
        abort_unless(is_file(database_path('seeders/RoleSeeder.php')), 422, 'Publish the role seeder first.');
        abort_unless(Schema::hasTable(config('permission.table_names.roles', 'roles')), 422, 'Run the permission migrations first.');
        $error = $this->seedRoles();
        if ($error !== null) {
            return back()->withErrors(['seeding' => $error]);
        }

        return back()->with('status', 'Roles seeded. No users were assigned roles.');
    }

    private function seedRoles(): ?string
    {
        if (! is_file(database_path('seeders/RoleSeeder.php')) || ! Schema::hasTable(config('permission.table_names.roles', 'roles'))) {
            return 'Role seeding could not start. Confirm that the seeder was published and permission migrations completed.';
        }
        try {
            if (! class_exists('Database\\Seeders\\RoleSeeder', false)) {
                require_once database_path('seeders/RoleSeeder.php');
            }
            $code = Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RoleSeeder', '--force' => true]);
        } catch (Throwable) {
            return 'Role seeding failed after migrations completed. Existing data was retained. Check the application seeder before retrying.';
        }

        return $code === 0 ? null : 'Role seeding did not finish successfully. Check the application seeder before retrying.';
    }

    public function save(Request $request, RoleSetup $setup): mixed
    {
        $keys = $request->only(['aws_access_key', 'aws_secret_key']);
        $request->replace($request->except(['aws_access_key', 'aws_secret_key']));
        $request->query->remove('aws_access_key');
        $request->query->remove('aws_secret_key');
        if ($request->boolean('mappings_present') && ! $request->exists('mappings')) {
            $request->merge(['mappings' => []]);
        }
        $sync = $request->has('sync') ? app(SyncSetup::class)->prepare((array) $request->input('sync'), $keys) : null;
        $data = $request->validate([
            'mappings' => ['present', 'array', 'max:100'],
            'mappings.*' => ['array:source,targets'],
            'mappings.*.source' => ['nullable', 'string', 'max:128', 'regex:/^[^,\\p{C}]+$/uD'],
            'mappings.*.targets' => ['sometimes', 'array', 'max:100'],
            'mappings.*.targets.*' => ['string', Rule::in($setup->mappableRoles())],
        ]);
        $map = [];
        foreach ($data['mappings'] as $row) {
            $targets = array_values(array_unique($row['targets'] ?? []));
            if ($targets !== []) {
                Validator::make($row, ['source' => ['required']])->validate();
                $map[$row['source']] = array_values(array_unique(array_merge($map[$row['source']] ?? [], $targets)));
            }
        }
        if ($sync !== null && $sync['enabled'] && $sync['roles'] && $map === []) {
            throw ValidationException::withMessages(['mappings' => 'Map at least one Cognito role to a role in '.config('app.name').' before enabling role sync.']);
        }
        $setup->save($map, $sync);
        $request->attributes->set('cognito.role_mapping_saved', true);
        if ($request->attributes->get('cognito.temporary_role_setup') === true) {
            return response()->view('cognito::role-setup-complete', ['publicSetup' => $request->attributes->get('cognito.pending_role_setup') === true]);
        }

        return back()->with('status', 'Cognito settings and role mapping saved. They apply to future events and sign-ins; existing users were not changed.');
    }
}
