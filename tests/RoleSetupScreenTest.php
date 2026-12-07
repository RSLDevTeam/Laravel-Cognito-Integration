<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\Settings;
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
        (new CognitoServiceProvider($this->app))->boot();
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
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->assertSame(0, Role::count());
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

    public function test_saved_mapping_is_persistent_and_used_by_role_rules_on_future_signins(): void
    {
        $user = $this->administrator();
        Role::create(['name' => 'administrator', 'guard_name' => 'web']);
        $this->get('/cognito/role-setup')->assertOk()
            ->assertSee('<option value="administrator" >administrator</option>', false);
        $this->from('/cognito/role-setup')
            ->post('/cognito/role-setup', ['mappings' => [['source' => 'power', 'targets' => ['administrator']]]])
            ->assertRedirect('/')->assertSessionHas('status');
        $this->assertSame(['power' => ['administrator']], (new RoleSetup)->saved()['map']);
        $this->assertTrue(app(Settings::class)->get('roles.enabled'));
        $this->assertFalse(app(RoleSetup::class)->pending());
        $this->assertFalse($user->hasRole('administrator'));
        $identity = new VerifiedIdentity(['iss' => 'https://issuer.example', 'sub' => 'subject', 'custom:user_role' => 'power']);
        app(RoleRules::class)->apply($user, $identity);
        $this->assertTrue($user->fresh()->hasRole('administrator'));
    }

    public function test_mapping_rejects_missing_wrong_guard_and_app_preserved_roles(): void
    {
        $this->administrator();
        config(['cognito.roles.preserve' => ['administrator']]);
        Role::create(['name' => 'administrator', 'guard_name' => 'web']);
        Role::create(['name' => 'editor', 'guard_name' => 'api']);
        foreach (['missing', 'administrator', 'editor'] as $role) {
            $this->postJson('/cognito/role-setup', ['mappings' => [['source' => 'student', 'targets' => [$role]]]])->assertUnprocessable();
        }
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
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
        $this->get('/cognito/role-setup')->assertOk()->assertViewHas('mappingRows', [['source' => 'student', 'targets' => ['learner']]])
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
