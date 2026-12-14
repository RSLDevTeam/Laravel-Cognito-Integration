<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\RolePreparation;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncSetup;
use RSL\LaravelCognito\Services\WebsiteMigrations;
use RSL\LaravelCognito\Services\WebsiteSettings;
use Spatie\Permission\Models\Role;
use Throwable;

final class RoleSetupController
{
    private const ROLE_NAME_RULES = ['required', 'string', 'max:128', 'regex:/^[\\pL\\pN][\\pL\\pN ._:-]*$/uD'];

    public function show(Request $request, RoleSetup $setup, RolePreparation $preparation, WebsiteMigrations $migrations, Settings $settings): mixed
    {
        $saved = $setup->saved();
        $map = $saved['map'] ?? config('cognito.roles.map', []);
        $syncExclusions = $settings->get('roles.sync_exclusions', []);
        $mappingRows = [];
        foreach ($map as $source => $targets) {
            $mappingRows[] = [
                'source' => (string) $source,
                'targets' => (array) $targets,
                'sync_to_cognito' => ! in_array((string) $source, $syncExclusions, true),
            ];
        }
        $oldRows = $request->old('mappings');
        if ($oldRows !== null) {
            $mappingRows = is_array($oldRows) ? array_slice(array_values($oldRows), 0, 100) : [];
            $mappingRows = array_values(array_filter($mappingRows, fn ($row) => is_array($row) && is_string($row['source'] ?? null)));
        }

        $user = $request->user(config('cognito.guard'));
        $canEditLocalUrls = RoleSetup::allowsGuestSetup();
        $urls = [];
        foreach (['callback_uri', 'logout_uri'] as $key) {
            $value = $settings->get($key);
            if ($canEditLocalUrls) {
                $value = $request->old('local_urls.'.$key, $value);
            }
            $urls[$key] = is_string($value) ? $value : '';
        }

        $localRoles = $setup->localRoles();
        $mappableRoles = $setup->mappableRoles();
        $roleClaim = $request->old('role_claim', $saved['role_claim'] ?? '');

        return response()->view('cognito::role-setup', [
            'mappingRows' => $mappingRows,
            'roleClaim' => is_string($roleClaim) ? $roleClaim : '',
            'configuredRoleClaim' => config('cognito.roles.claim'),
            'roles' => $mappableRoles,
            'localOnlyRoles' => array_values(array_diff($localRoles, $mappableRoles)),
            'rolesReady' => $setup->rolesReady(),
            'pending' => $setup->pending(),
            'sync' => app(SyncSetup::class)->form(),
            'hasCredentials' => ! empty(app(SyncSetup::class)->options()['credentials']),
            'callbackUrl' => $urls['callback_uri'],
            'logoutUrl' => $urls['logout_uri'],
            'canEditLocalUrls' => $canEditLocalUrls,
            'canEditConnection' => WebsiteSettings::canManage($request),
            'databaseReady' => $preparation->ready(),
            'migrationPlan' => $migrations->available() ? $migrations->plan() : null,
        ] + $setup->choices($user));
    }

    public function initialize(Request $request, WebsiteMigrations $migrations, RolePreparation $roles): mixed
    {
        abort_unless($migrations->available(), 404);
        $data = $request->validate(['migration_plan' => ['required', 'string', 'size:64']]);
        $reviewed = $migrations->plan();
        $redirect = redirect()->route(config('cognito.routes.name_prefix').'role-setup');
        if (! hash_equals($reviewed['fingerprint'], $data['migration_plan'])) {
            return $redirect->withErrors(['setup' => 'The migration list changed. Review the updated list and try again.']);
        }

        try {
            $published = $roles->prepare()['migration'];
            $prepared = $migrations->plan();
            if (array_diff_assoc($reviewed['hashes'], $prepared['hashes']) !== []
                || array_diff_assoc($prepared['hashes'], $reviewed['hashes'] + $published) !== []
                || in_array(false, $prepared['hashes'], true)) {
                return $redirect->withErrors(['setup' => 'The migration list changed during preparation. Review it and try again.']);
            }
            if ($prepared['files'] !== [] && Artisan::call('migrate', [
                '--path' => array_values($prepared['files']), '--realpath' => true, '--no-interaction' => true,
            ]) !== 0) {
                return $redirect->withErrors(['setup' => 'Database setup did not finish. Review the remaining migrations before retrying.']);
            }
        } catch (Throwable $exception) {
            $reason = $exception instanceof CognitoException ? $exception->reason : null;
            Log::warning('Cognito database preparation failed.', ['reason' => $reason, 'exception_type' => get_class($exception)]);

            return $redirect->withErrors(['setup' => match ($reason) {
                'permission_migration_requires_custom_keys' => 'Prepare a Spatie migration that matches your UUID or ULID user keys, then try again.',
                'existing_role_api_requires_custom_adapter' => 'This user model already has role methods. Use a compatible role adapter.',
                'host_user_model_not_editable', 'permission_files_not_writable' => 'The application files could not be updated. Prepare role support through Artisan.',
                default => 'Database setup did not finish. Some changes may have been applied. Review the remaining migrations and check the application log.',
            }]);
        }

        return $redirect->with('status', 'Database setup complete. You can now create or map local roles.');
    }

    public function createRole(Request $request, RoleSetup $setup): mixed
    {
        abort_unless($setup->rolesReady(), 422, 'Run the permission migrations first.');
        $data = $request->validate(['name' => self::ROLE_NAME_RULES]);
        $model = config('permission.models.role');
        $role = $model::findOrCreate($data['name'], config('cognito.guard'));

        return response()->json([
            'name' => $role->name,
            'mappable' => ! app(RoleRules::class)->isProtected($role->name),
        ]);
    }

    public function renameRole(Request $request, RoleSetup $setup): mixed
    {
        $data = $request->validate(['role' => ['required', 'string', 'max:128'], 'name' => self::ROLE_NAME_RULES]);
        $this->assertUnprotectedRole($data['name']);

        return DB::transaction(function () use ($data, $setup) {
            $role = $this->unusedRole($data['role'], $setup);
            if ($role->newQuery()->where('guard_name', $role->guard_name)->where('name', $data['name'])->whereKeyNot($role->getKey())->exists()) {
                throw ValidationException::withMessages(['name' => 'A local role already has this name.']);
            }
            $role->update(['name' => $data['name']]);

            return response()->json([
                'name' => $role->name,
                'nameStillExists' => in_array($data['role'], $setup->localRoles(), true),
            ]);
        });
    }

    public function deleteRole(Request $request, RoleSetup $setup): mixed
    {
        $data = $request->validate(['role' => ['required', 'string', 'max:128']]);

        return DB::transaction(function () use ($data, $setup) {
            $this->unusedRole($data['role'], $setup)->delete();

            return response()->json([
                'name' => $data['role'],
                'nameStillExists' => in_array($data['role'], $setup->localRoles(), true),
            ]);
        });
    }

    private function unusedRole(string $name, RoleSetup $setup): Role
    {
        abort_unless($setup->rolesReady(), 422, 'Run the permission migrations first.');
        $this->assertUnprotectedRole($name);
        $model = config('permission.models.role');
        abort_unless(is_string($model) && is_a($model, Role::class, true), 422, 'Manage roles for this permission model in your application.');
        $role = $model::query()->where('name', $name)->where('guard_name', config('cognito.guard'))->lockForUpdate()->firstOrFail();
        $this->assertUnprotectedRole($role->name);

        $saved = $setup->saved();
        if (($saved['default_role'] ?? null) === $role->name) {
            throw ValidationException::withMessages(['role' => 'Choose another default local role before changing this role.']);
        }
        foreach ([$saved['map'] ?? [], config('cognito.roles.map', [])] as $map) {
            foreach ($map as $targets) {
                if (in_array($role->name, (array) $targets, true)) {
                    throw ValidationException::withMessages(['role' => 'Remove this role from its saved mappings before changing it.']);
                }
            }
        }
        $assignments = $role->getConnection()->table(config('permission.table_names.model_has_roles'));
        if ($assignments->where(config('permission.column_names.role_pivot_key') ?? 'role_id', $role->getKey())->exists() || $role->permissions()->exists()) {
            throw ValidationException::withMessages(['role' => 'Manage roles that have users or permissions in your application.']);
        }

        return $role;
    }

    private function assertUnprotectedRole(string $name): void
    {
        if (app(RoleRules::class)->isProtected($name)) {
            throw ValidationException::withMessages(['name' => 'This role is configured to be managed in the host application.']);
        }
    }

    public function save(Request $request, RoleSetup $setup, Settings $settings): mixed
    {
        $keys = $request->only(['aws_access_key', 'aws_secret_key']);
        $request->replace($request->except(['aws_access_key', 'aws_secret_key']));
        $request->query->remove('aws_access_key');
        $request->query->remove('aws_secret_key');
        if ($request->boolean('mappings_present') && ! $request->exists('mappings')) {
            $request->merge(['mappings' => []]);
        }
        $sync = $request->has('sync') ? app(SyncSetup::class)->prepare((array) $request->input('sync'), $keys) : null;
        $mappableRoles = $setup->mappableRoles();
        $data = $request->validate([
            'local_urls' => RoleSetup::allowsGuestSetup() ? ['sometimes', 'array:callback_uri,logout_uri'] : ['prohibited'],
            'local_urls.callback_uri' => ['nullable', 'string', 'max:2048'],
            'local_urls.logout_uri' => ['nullable', 'string', 'max:2048'],
            'role_claim' => ['sometimes', 'nullable', 'string', 'max:128', 'regex:/^custom:[A-Za-z0-9_]+$/D'],
            'mappings' => ['present', 'array', 'max:100'],
            'mappings.*' => ['array:source,targets,sync_to_cognito'],
            'mappings.*.source' => ['nullable', 'string', 'max:128', 'regex:/^[^,\\p{C}]+$/uD'],
            'mappings.*.targets' => ['sometimes', 'array', 'max:100'],
            'mappings.*.targets.*' => ['string', Rule::in($mappableRoles)],
            'mappings.*.sync_to_cognito' => ['sometimes', 'boolean'],
        ]);
        $map = [];
        $syncChoices = [];
        foreach ($data['mappings'] as $row) {
            $targets = $row['targets'] ?? [];
            if ($targets !== []) {
                Validator::make($row, ['source' => ['required']])->validate();
                $map[$row['source']] = array_values(array_unique(array_merge($map[$row['source']] ?? [], $targets)));
                if (isset($row['sync_to_cognito'])) {
                    $syncChoices[$row['source']] = ($syncChoices[$row['source']] ?? true) && (bool) $row['sync_to_cognito'];
                }
            }
        }
        if ($sync !== null && $sync['enabled'] && $sync['roles'] && $map === []) {
            throw ValidationException::withMessages(['mappings' => 'Map at least one Cognito role to a role in '.config('app.name').' before enabling role sync.']);
        }
        $urls = isset($data['local_urls']) && RoleSetup::allowsGuestSetup() ? $setup->prepareLocalUrls($data['local_urls'], $settings) : null;
        $roleClaim = array_key_exists('role_claim', $data) ? ($data['role_claim'] ?? '') : null;
        $choices = $setup->validateChoices($request->only(['default_role', 'highest_role']), $request->user(config('cognito.guard')), $map);
        $syncExclusions = array_merge(
            array_diff($settings->get('roles.sync_exclusions', []), array_keys($syncChoices)),
            array_map('strval', array_keys(array_filter($syncChoices, fn (bool $enabled) => ! $enabled))),
        );
        $setup->save($map, $sync, $urls, $roleClaim, $choices, $syncExclusions);

        return redirect('/')
            ->with(RoleSetup::HOME_REDIRECT_FLASH, true)
            ->with('status', 'Cognito settings and role mapping saved. They apply to future events, sign-ins and sign-outs; existing users were not changed.');
    }

    public function saveChoices(Request $request, RoleSetup $setup, Settings $settings): mixed
    {
        abort_unless(WebsiteSettings::canManage($request), 403);
        $choices = $setup->validateChoices($request->only(['default_role', 'highest_role']), $request->user(config('cognito.guard')), $settings->get('roles.map', []));
        $setup->saveChoices($choices);

        return redirect()->route(config('cognito.routes.name_prefix').'settings')->with('status', 'Cognito role settings saved.');
    }
}
