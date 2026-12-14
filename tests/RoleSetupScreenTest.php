<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Database\Seeders\CognitoSettingsPermissionSeeder;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\Settings;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

final class RoleSetupScreenTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PermissionServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('auth.providers.users.model', FeatureUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
        $this->app->useDatabasePath($this->directory.'/database');
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        (require __DIR__.'/../vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();
        Route::middleware('web')->get('/setup-notice-test', fn () => response('<html><body>Home</body></html>'));
    }

    private function administrator(): FeatureUser
    {
        $user = FeatureUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password']);
        Gate::define('cognito-manage-role-setup', fn ($candidate) => $candidate->id === $user->id);
        $this->actingAs($user);

        return $user;
    }

    public function test_administrator_mutations_still_require_csrf(): void
    {
        $this->administrator();
        $this->app->instance('env', 'local');
        $this->get('/cognito/role-setup')->assertOk();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertStatus(419);
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->post('/cognito/role-setup', ['mappings' => [], '_token' => session()->token()])->assertRedirect();
    }

    public function test_setup_is_denied_without_the_host_gate_even_for_authenticated_users(): void
    {
        $this->get('/cognito/role-setup')->assertForbidden();
        $user = FeatureUser::create(['name' => 'User', 'email' => 'user@example.test', 'password' => 'password']);
        $this->actingAs($user);
        foreach (['/cognito/role-setup', '/cognito/role-setup/roles'] as $url) {
            $this->post($url)->assertForbidden();
        }
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/settings/return')->assertForbidden();
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->assertSame(0, Role::count());
    }

    public function test_both_setup_pages_can_return_to_the_application_during_pending_review(): void
    {
        $this->administrator();
        Gate::define('cognito-manage-settings', fn () => true);
        Route::middleware('web')->get('/dashboard', fn () => response('<html><body>Application dashboard</body></html>'));
        config(['cognito.fallback' => '/dashboard?tab=overview']);

        foreach (['/cognito/settings', '/cognito/role-setup'] as $path) {
            $this->get($path)->assertOk()->assertSee('Back to application')
                ->assertSee('action="'.route('cognito.settings.return').'"', false);
        }
        $return = $this->post('/cognito/settings/return');
        $return->assertRedirect('/dashboard?tab=overview');
        $this->get('/dashboard?tab=overview')->assertOk()->assertSee('Application dashboard');
        $this->get('/dashboard?tab=overview')->assertRedirect('/cognito/settings');
    }

    public function test_role_setup_administrator_can_return_and_invalid_fallback_uses_application_root(): void
    {
        $this->administrator();
        config(['cognito.fallback' => '/%2Fexternal.example']);

        $this->get('/cognito/settings')->assertForbidden();
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Back to application');
        $this->post('/cognito/settings/return')->assertRedirect('/');
    }

    public function test_first_install_seeder_bootstraps_only_the_selected_local_administrator(): void
    {
        $this->artisan('db:seed', ['--class' => CognitoSettingsPermissionSeeder::class, '--no-interaction' => true])->assertSuccessful();
        $this->assertSame(0, FeatureUser::count());
        $this->assertSame(['administrator'], Role::pluck('name')->all());
        $this->assertSame(['cognito-manage-role-setup', 'cognito-manage-settings'], Permission::orderBy('name')->pluck('name')->all());

        config(['cognito.provisioning.create_users' => true]);
        (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
        $this->fakeKeys();
        $this->cognitoSignIn(Http::fakeSequence('https://test.auth.*'), null);
        $admin = FeatureUser::where('email', $this->claims()['email'])->sole();
        $otherAdmin = FeatureUser::create(['name' => 'Other admin', 'email' => 'other-admin@example.test', 'password' => 'password']);
        $otherAdmin->assignRole('administrator');
        $this->get('/cognito/settings')->assertForbidden();
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->assertSame([], $admin->getRoleNames()->all());

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->artisan('db:seed', ['--class' => CognitoSettingsPermissionSeeder::class])
                ->expectsQuestion('Existing local account email for Cognito administration (leave blank to seed the role and permissions only)', strtoupper($admin->email))
                ->assertSuccessful();
        }

        $this->assertSame(1, Role::count());
        $this->assertSame(2, Permission::count());
        $this->assertEqualsCanonicalizing(['cognito-manage-settings', 'cognito-manage-role-setup'], $admin->fresh()->getDirectPermissions()->pluck('name')->all());
        $this->assertSame(['administrator'], $admin->fresh()->getRoleNames()->all());
        $this->actingAs($admin->fresh())->get('/cognito/settings')->assertOk();
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Use setup permissions');
        $this->post('/cognito/role-setup', [
            'highest_role' => '',
            'mappings' => [['source' => 'administrator', 'targets' => ['administrator'], 'sync_to_cognito' => '0']],
        ])->assertRedirect('/')->assertSessionHasNoErrors();
        $this->post('/cognito/settings/roles', ['highest_role' => ''])->assertRedirect('/cognito/settings')->assertSessionHasNoErrors();
        $this->assertNull(app(RoleSetup::class)->highestRole());
        $this->assertSame(['administrator' => ['administrator']], app(Settings::class)->get('roles.map'));
        $this->actingAs($otherAdmin)->get('/cognito/settings')->assertForbidden();
        $this->get('/cognito/role-setup')->assertForbidden();
    }

    public function test_administrator_can_create_local_roles_but_cannot_run_deployment_actions(): void
    {
        $user = $this->administrator();
        config(['cognito.roles.preserve' => ['Owner']]);
        $this->get('/cognito/setup')->assertRedirect('/cognito/role-setup');
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Save setup and role mapping');
        foreach (['publish', 'prepare', 'initialize', 'migrate', 'seed'] as $action) {
            $this->post('/cognito/role-setup/'.$action)->assertNotFound();
        }
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Content editor'])->assertOk()
            ->assertJsonPath('name', 'Content editor')->assertJsonPath('mappable', true);
        foreach (['Administrator', 'admin', 'super_admin', 'Owner', 'Administrator'] as $name) {
            $this->postJson('/cognito/role-setup/roles', ['name' => $name])->assertOk()
                ->assertJsonPath('name', $name)->assertJsonPath('mappable', $name !== 'Owner');
        }
        $this->assertSame(5, Role::count());
        $this->assertSame([], $user->fresh()->getRoleNames()->all());
        $this->get('/cognito/role-setup')->assertOk()
            ->assertViewHas('roles', ['Administrator', 'Content editor', 'admin', 'super_admin'])
            ->assertViewHas('localOnlyRoles', ['Owner']);
    }

    public function test_multiple_roles_can_be_created_renamed_and_deleted_independently(): void
    {
        $this->administrator();
        $endpoint = '/cognito/role-setup/roles';
        $this->postJson($endpoint, ['name' => 'Writer'])->assertOk();
        $this->postJson($endpoint, ['name' => 'Reader'])->assertOk();
        $this->patchJson($endpoint, ['role' => 'Writer', 'name' => 'Reader'])->assertUnprocessable();
        $this->patchJson($endpoint, ['role' => 'Writer', 'name' => 'Editor'])->assertOk()->assertJsonPath('name', 'Editor');
        $this->deleteJson($endpoint, ['role' => 'Reader'])->assertOk();
        $this->get('/cognito/role-setup')->assertOk()->assertViewHas('roles', ['Editor']);
    }

    public function test_role_setup_lists_existing_roles_once_across_guards(): void
    {
        $this->administrator();
        config(['app.name' => 'MusicTeacher', 'cognito.roles.preserve' => ['administrator']]);
        foreach (['web' => ['teacher', 'administrator'], 'api' => ['teacher', 'administrator', 'receptionist'], 'staff' => ['receptionist']] as $guard => $names) {
            foreach ($names as $name) {
                Role::create(['name' => $name, 'guard_name' => $guard]);
            }
        }

        $this->get('/cognito/role-setup')->assertOk()
            ->assertViewHas('roles', ['teacher'])
            ->assertViewHas('localOnlyRoles', ['administrator', 'receptionist'])
            ->assertSee('Manage roles in MusicTeacher')
            ->assertSee('<option value="administrator" disabled>administrator (local only)</option>', false)
            ->assertSee('<option value="receptionist" disabled>receptionist (local only)</option>', false)
            ->assertDontSee('<option value="receptionist">', false);

        $endpoint = '/cognito/role-setup/roles';
        $this->patchJson($endpoint, ['role' => 'teacher', 'name' => 'receptionist'])->assertOk()
            ->assertJsonPath('nameStillExists', true);
        $this->deleteJson($endpoint, ['role' => 'receptionist'])->assertOk()
            ->assertJsonPath('nameStillExists', true);
        $this->get('/cognito/role-setup')->assertOk()
            ->assertViewHas('roles', [])
            ->assertViewHas('localOnlyRoles', ['administrator', 'receptionist', 'teacher']);
    }

    public function test_roles_in_use_or_preserved_by_the_app_cannot_be_changed_from_setup(): void
    {
        $admin = $this->administrator();
        config(['cognito.roles.preserve' => ['administrator']]);
        $endpoint = '/cognito/role-setup/roles';
        $assigned = Role::create(['name' => 'Assigned', 'guard_name' => 'web']);
        $admin->assignRole($assigned);
        Role::create(['name' => 'Mapped', 'guard_name' => 'web']);
        Role::create(['name' => 'administrator', 'guard_name' => 'web']);
        app(RoleSetup::class)->save(['member' => ['Mapped']]);

        foreach (['Assigned', 'Mapped', 'administrator'] as $role) {
            $this->patchJson($endpoint, ['role' => $role, 'name' => 'Renamed'])->assertUnprocessable();
            $this->deleteJson($endpoint, ['role' => $role])->assertUnprocessable();
        }
        $this->assertSame(3, Role::count());
    }

    public function test_saved_mapping_persists_spatie_roles_on_first_and_returning_cognito_signins(): void
    {
        $admin = $this->administrator();
        config(['cognito.provisioning.create_users' => true]);
        (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
        foreach (['administrator', 'teacher', 'local-only', 'new-member'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }
        $this->get('/cognito/role-setup')->assertOk()
            ->assertSee('<option value="administrator" >administrator</option>', false);
        $this->from('/cognito/role-setup')
            ->post('/cognito/role-setup', ['role_claim' => 'custom:app_roles', 'default_role' => 'new-member', 'mappings' => [
                ['source' => 'instructor', 'targets' => ['teacher']],
                ['source' => 'administrator', 'targets' => ['administrator']],
            ]])
            ->assertRedirect('/')->assertSessionHas('status');
        $this->assertSame(['instructor' => ['teacher'], 'administrator' => ['administrator']], (new RoleSetup)->saved()['map']);
        $this->assertTrue(app(Settings::class)->get('roles.enabled'));
        $this->assertFalse(app(RoleSetup::class)->pending());
        $this->assertSame([], $admin->fresh()->getRoleNames()->all());

        $this->fakeKeys();
        $tokens = Http::fakeSequence('https://test.auth.*');
        $this->cognitoSignIn($tokens, 'instructor, administrator');
        $user = FeatureUser::where('email', $this->claims()['email'])->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertEqualsCanonicalizing(['teacher', 'administrator'], $user->getRoleNames()->all());
        $user->assignRole('local-only');

        $this->cognitoSignIn($tokens, 'administrator');
        $this->assertAuthenticatedAs($user);
        $this->assertEqualsCanonicalizing(['administrator', 'local-only'], $user->fresh()->getRoleNames()->all());

        $this->cognitoSignIn($tokens, 'unmapped');
        $this->assertEqualsCanonicalizing(['new-member', 'local-only'], $user->fresh()->getRoleNames()->all());

        Role::findByName('teacher', 'web')->delete();
        $this->cognitoSignIn($tokens, 'instructor');
        $this->assertEqualsCanonicalizing(['new-member', 'local-only'], $user->fresh()->getRoleNames()->all());

        $this->cognitoSignIn($tokens, 'instructor, administrator');
        $this->assertEqualsCanonicalizing(['administrator', 'local-only'], $user->fresh()->getRoleNames()->all());

        $this->cognitoSignIn($tokens, '');
        $this->assertEqualsCanonicalizing(['new-member', 'local-only'], $user->fresh()->getRoleNames()->all());
        $this->cognitoSignIn($tokens, null);
        $this->assertEqualsCanonicalizing(['new-member', 'local-only'], $user->fresh()->getRoleNames()->all());
    }

    public function test_role_mapping_outbound_sync_is_checked_by_default_and_can_be_disabled_and_restored(): void
    {
        $this->administrator();
        Role::create(['name' => 'administrator', 'guard_name' => 'web']);
        $endpoint = '/cognito/role-setup';
        $mapping = ['source' => 'admin', 'targets' => ['administrator']];
        $this->post($endpoint, ['mappings' => [$mapping]])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($endpoint)->assertSee('name="mappings[0][sync_to_cognito]" value="1" checked', false);

        $this->post($endpoint, ['mappings' => [$mapping + ['sync_to_cognito' => '0']]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['admin'], app(Settings::class)->get('roles.sync_exclusions'));
        $this->assertSame(['admin' => ['administrator']], app(Settings::class)->get('roles.map'));
        $this->get($endpoint)->assertDontSee('name="mappings[0][sync_to_cognito]" value="1" checked', false);

        $this->post($endpoint, ['mappings' => [$mapping]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['admin'], app(Settings::class)->get('roles.sync_exclusions'));

        $this->post($endpoint, ['mappings' => [$mapping + ['sync_to_cognito' => '1']]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(Settings::class)->get('roles.sync_exclusions'));
    }

    private function cognitoSignIn(ResponseSequence $tokens, ?string $roles): void
    {
        auth()->guard('web')->logout();
        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->withCookie(config('session.cookie'), session()->getId());
        $claims = ['nonce' => $query['nonce'], 'custom:user_role' => 'instructor'];
        if ($roles !== null) {
            $claims['custom:app_roles'] = $roles;
        }
        $tokens->push(['id_token' => $this->signed($claims)]);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]))->assertRedirect('/');
    }

    public function test_role_claim_override_can_be_saved_retained_and_cleared(): void
    {
        $this->administrator();
        config(['cognito.roles.claim' => 'custom:configured_roles']);
        $endpoint = '/cognito/role-setup';
        $this->post($endpoint, ['mappings' => []])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('custom:configured_roles', app(Settings::class)->get('roles.claim'));

        $this->post($endpoint, ['mappings' => [], 'role_claim' => 'custom:app_roles'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($endpoint)->assertViewHas('roleClaim', 'custom:app_roles');
        $this->post($endpoint, ['mappings' => []])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($endpoint, ['mappings' => [], 'role_claim' => 'email'])->assertUnprocessable()->assertJsonValidationErrors('role_claim');
        $this->assertSame('custom:app_roles', app(Settings::class)->get('roles.claim'));

        $this->post($endpoint, ['mappings' => [], 'role_claim' => ''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('custom:configured_roles', app(Settings::class)->get('roles.claim'));
    }

    public function test_mapping_rejects_missing_wrong_guard_and_app_preserved_roles(): void
    {
        $this->administrator();
        config(['cognito.roles.preserve' => ['administrator']]);
        Role::create(['name' => 'administrator', 'guard_name' => 'web']);
        Role::create(['name' => 'editor', 'guard_name' => 'api']);
        foreach (['missing', 'administrator', 'editor'] as $role) {
            $this->postJson('/cognito/role-setup', ['mappings' => [['source' => 'student', 'targets' => [$role]]]])->assertUnprocessable();
            $this->postJson('/cognito/role-setup', ['mappings' => [], 'default_role' => $role])->assertUnprocessable()->assertJsonValidationErrors('default_role');
        }
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
    }

    public function test_default_role_can_be_saved_without_mappings_and_must_be_cleared_before_deletion(): void
    {
        $this->administrator();
        Role::create(['name' => 'new-member', 'guard_name' => 'web']);
        $endpoint = '/cognito/role-setup';
        $this->post($endpoint, ['mappings' => [], 'default_role' => 'new-member'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(app(Settings::class)->get('roles.enabled'));
        $this->get($endpoint)->assertViewHas('defaultRole', 'new-member');
        $this->deleteJson($endpoint.'/roles', ['role' => 'new-member'])->assertUnprocessable()->assertJsonValidationErrors('role');

        $this->post($endpoint, ['mappings' => [], 'default_role' => ''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse(app(Settings::class)->get('roles.enabled'));
        $this->deleteJson($endpoint.'/roles', ['role' => 'new-member'])->assertOk();
    }

    public function test_local_creation_assigns_the_saved_default_without_outbound_sync(): void
    {
        $admin = $this->administrator();
        foreach (['member', 'teacher'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }
        $mappings = [['source' => 'instructor', 'targets' => ['teacher']]];
        $endpoint = '/cognito/role-setup';
        $this->post($endpoint, ['default_role' => 'member', 'mappings' => $mappings])->assertRedirect()->assertSessionHasNoErrors();

        $user = FeatureUser::create(['name' => 'Local user', 'email' => 'local@example.test', 'password' => 'password']);
        $this->assertSame(['member'], $user->fresh()->getRoleNames()->all());
        $this->assertSame([], $admin->fresh()->getRoleNames()->all());

        $this->post($endpoint, ['default_role' => '', 'mappings' => $mappings])->assertRedirect()->assertSessionHasNoErrors();
        $user = FeatureUser::create(['name' => 'Second user', 'email' => 'second@example.test', 'password' => 'password']);
        $this->assertSame([], $user->fresh()->getRoleNames()->all());
    }

    public function test_highest_role_locks_setup_even_when_local_guest_setup_is_enabled(): void
    {
        $admin = $this->administrator();
        Gate::define('cognito-manage-settings', fn () => true);
        $highest = Role::create(['name' => 'super admin', 'guard_name' => 'web']);
        Role::create(['name' => 'teacher', 'guard_name' => 'web']);
        $endpoint = '/cognito/role-setup';
        $this->get($endpoint)->assertOk()->assertSee('Highest role for setup access')->assertSee('Default local role');
        $this->postJson($endpoint, ['mappings' => [], 'highest_role' => 'super admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('highest_role');
        $admin->assignRole($highest);

        foreach ([['default_role' => 'super admin'], ['mappings' => [['source' => 'admin', 'targets' => ['super admin']]]]] as $choices) {
            $this->postJson($endpoint, $choices + ['mappings' => [], 'highest_role' => 'super admin'])
                ->assertUnprocessable()->assertJsonValidationErrors('highest_role');
        }
        $this->post($endpoint, ['mappings' => [], 'highest_role' => 'super admin', 'default_role' => 'teacher'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($endpoint)->assertViewHas('highestRole', 'super admin')->assertViewHas('roles', ['teacher']);
        $this->postJson($endpoint, ['mappings' => [], 'highest_role' => ''])->assertUnprocessable()->assertJsonValidationErrors('highest_role');

        $other = FeatureUser::create(['name' => 'Other admin', 'email' => 'other@example.test', 'password' => 'password']);
        Gate::define('cognito-manage-role-setup', fn ($user) => $user->id === $other->id);
        $this->get($endpoint)->assertOk();
        $this->actingAs($other);
        $this->get($endpoint)->assertForbidden();
        $this->get('/cognito/settings')->assertForbidden();
        $this->postJson($endpoint.'/roles', ['name' => 'Extra'])->assertForbidden();
        $this->postJson('/cognito/settings/roles', ['default_role' => 'teacher'])->assertForbidden();

        auth()->guard('web')->logout();
        $this->app->instance('env', 'local');
        config(['cognito.setup.public_access' => true]);
        $this->get('/cognito/setup')->assertForbidden();
        $this->get($endpoint)->assertForbidden();
        $this->get('/cognito/settings')->assertForbidden();
    }

    public function test_website_settings_can_save_both_role_choices_without_replacing_configured_mappings(): void
    {
        $admin = $this->administrator();
        Gate::define('cognito-manage-settings', fn () => true);
        $admin->assignRole(Role::create(['name' => 'owner', 'guard_name' => 'web']));
        Role::create(['name' => 'member', 'guard_name' => 'web']);
        config(['cognito.roles.map' => ['instructor' => ['teacher']], 'cognito.roles.create_mapped' => true]);
        $settings = app(Settings::class);

        $this->get('/cognito/settings')->assertOk()->assertSee('Default local role')->assertSee('Highest role for setup access');
        $this->from('/cognito/settings')->post('/cognito/settings/roles', ['default_role' => 'member', 'highest_role' => 'owner'])
            ->assertRedirect('/cognito/settings')->assertSessionHasNoErrors();
        $this->assertSame(['instructor' => ['teacher']], $settings->get('roles.map'));
        $this->assertTrue($settings->get('roles.create_mapped'));
        $this->assertSame('member', $settings->get('roles.default'));
        $this->assertTrue(app(RoleSetup::class)->pending());
        $this->get('/cognito/role-setup')->assertViewHas('highestRole', 'owner')->assertViewHas('defaultRole', 'member');
    }

    public function test_role_save_lands_on_home_even_when_connection_review_is_pending(): void
    {
        $this->app->instance('env', 'local');
        config(['cognito.setup.public_access' => true]);
        Route::middleware('web')->get('/', fn () => response('<html><body>Application home</body></html>'));
        Role::create(['name' => 'teacher', 'guard_name' => 'web']);

        $this->get('/')->assertRedirect('/cognito/settings');
        $this->followingRedirects()->post('/cognito/role-setup', [
            '_token' => session()->token(),
            'mappings' => [['source' => 'instructor', 'targets' => ['teacher']]],
        ])->assertOk()->assertSee('Application home')->assertSee('Cognito configuration needs review');
        $this->assertSame(['instructor' => ['teacher']], app(RoleSetup::class)->saved()['map']);
        $this->get('/')->assertRedirect('/cognito/settings');
    }

    public function test_mapping_builder_starts_empty_and_only_renders_existing_mappings(): void
    {
        $this->administrator();
        config(['app.name' => 'Music & Lessons']);
        Role::create(['name' => 'learner', 'guard_name' => 'web']);
        $this->get('/cognito/role-setup')->assertOk()->assertViewHas('mappingRows', [])
            ->assertSee('Create a role in Music & Lessons')->assertSee('Roles in Music & Lessons')
            ->assertSee('Add role mapping')->assertSee('No role mappings added.')->assertDontSee('name="mappings[0][source]"', false);
        app(RoleSetup::class)->save(['student' => ['learner']]);
        $this->get('/cognito/role-setup')->assertOk()->assertViewHas('mappingRows', [['source' => 'student', 'targets' => ['learner'], 'sync_to_cognito' => true]])
            ->assertSee('type="hidden" name="mappings[0][targets][]" value="learner"', false)
            ->assertSee('name="mappings[0][source]"', false)->assertDontSee('name="mappings[1][source]"', false);
    }

    public function test_removing_all_mapping_rows_can_save_an_empty_mapping(): void
    {
        $this->administrator();
        app(RoleSetup::class)->save(['student' => ['learner']]);
        $this->post('/cognito/role-setup', ['mappings_present' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(RoleSetup::class)->saved()['map']);
    }

    public function test_validation_does_not_restore_rows_the_user_removed(): void
    {
        $this->administrator();
        app(RoleSetup::class)->save(['student' => ['learner']]);
        $this->from('/cognito/role-setup')->post('/cognito/role-setup', ['mappings_present' => '1', 'sync' => [
            'enabled' => '1', 'region' => 'eu-west-2', 'pool_id' => 'eu-west-2_TEST',
            'roles' => '1', 'role_attribute' => 'custom:user_role',
        ]])->assertRedirect('/cognito/role-setup')->assertSessionHasErrors('mappings');
        $this->get('/cognito/role-setup')->assertOk()->assertViewHas('mappingRows', []);
        $this->assertSame(['student' => ['learner']], app(RoleSetup::class)->saved()['map']);
    }

    public function test_setup_notice_is_only_shown_to_authorized_administrators_until_reviewed(): void
    {
        config(['cognito.protect_web_routes' => false]);
        $this->get('/setup-notice-test')->assertDontSee('Set up Cognito role mapping');
        $this->administrator();
        $this->get('/setup-notice-test')->assertSee('Set up Cognito role mapping')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/cognito/role-setup', ['mappings' => []])->assertRedirect();
        $this->get('/setup-notice-test')->assertDontSee('Set up Cognito role mapping');
        $saved = app(RoleSetup::class)->saved();
        $saved['version'] = 'previous-version';
        file_put_contents(app(RoleSetup::class)->path(), json_encode($saved));
        $this->get('/setup-notice-test')->assertSee('Set up Cognito role mapping');
    }
}
