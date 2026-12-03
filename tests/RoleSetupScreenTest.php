<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_guest_can_complete_setup_and_saving_revokes_the_link_and_browser_grant(): void
    {
        $token = app(RoleSetupLink::class)->issue();
        $this->get('/cognito/role-setup?setup_token='.$token)
            ->assertRedirect('/cognito/role-setup')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertGuest();
        $grant = session(RoleSetupLink::SESSION_KEY);
        $this->assertIsString($grant);
        $this->get('/cognito/role-setup')->assertOk()->assertSee('temporary setup session');
        $this->get('/cognito/role-setup?setup_token='.$token)->assertForbidden();
        $this->withSession([RoleSetupLink::SESSION_KEY => null])->get('/cognito/role-setup')->assertForbidden();
        $this->withSession([RoleSetupLink::SESSION_KEY => $grant]);
        $this->post('/cognito/role-setup/publish')->assertRedirect();
        $this->post('/cognito/role-setup/seed')->assertRedirect();
        $this->post('/cognito/role-setup', ['mappings' => [['source' => 'student', 'targets' => ['learner']]]])
            ->assertOk()->assertSee('Cognito role mapping saved')->assertSee('temporary setup link has expired');
        $this->assertSame(['student' => ['learner']], app(Settings::class)->get('roles.map'));
        $this->assertNull(session(RoleSetupLink::SESSION_KEY));
        $this->get('/cognito/role-setup?setup_token='.$token)->assertForbidden();
        $this->withSession([RoleSetupLink::SESSION_KEY => $grant]);
        $this->get('/cognito/role-setup')->assertForbidden();
        foreach (['/cognito/role-setup', '/cognito/role-setup/publish', '/cognito/role-setup/seed'] as $url) {
            $this->post($url, ['mappings' => []])->assertForbidden();
        }
    }

    public function test_invalid_expired_and_replaced_links_cannot_grant_guest_access(): void
    {
        $links = app(RoleSetupLink::class);
        $old = $links->issue();
        $token = $links->issue();
        foreach ([$old, str_repeat('a', 64), 'invalid'] as $invalid) {
            $this->get('/cognito/role-setup?setup_token='.$invalid)->assertForbidden();
        }
        $this->travel(30)->minutes();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertForbidden();
        $this->post('/cognito/role-setup/publish')->assertForbidden();
    }

    public function test_temporary_setup_access_still_requires_csrf_for_mutations(): void
    {
        // Exercise the framework's actual production middleware on Laravel 12 and 13.
        $this->app->instance('env', 'local');
        $token = app(RoleSetupLink::class)->issue();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertStatus(419);
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->post('/cognito/role-setup', ['mappings' => [], '_token' => session()->token()])->assertOk();
        $this->get('/cognito/role-setup')->assertForbidden();
    }

    public function test_guest_browser_access_expires_and_a_new_link_replaces_claimed_access(): void
    {
        $links = app(RoleSetupLink::class);
        $token = $links->issue();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect();
        $links->issue();
        $this->get('/cognito/role-setup')->assertForbidden();
        $token = $links->issue();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect();
        $this->travel(30)->minutes();
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertForbidden();
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
    }

    public function test_validation_failure_keeps_guest_access_and_an_empty_successful_mapping_ends_it(): void
    {
        $token = app(RoleSetupLink::class)->issue();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect();
        $this->postJson('/cognito/role-setup', ['mappings' => [['source' => 'student', 'targets' => ['missing']]]])->assertUnprocessable();
        $this->get('/cognito/role-setup')->assertOk();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertOk();
        $this->get('/cognito/role-setup')->assertForbidden();
    }

    public function test_a_mapping_commit_invalidates_access_even_before_token_file_cleanup(): void
    {
        $links = app(RoleSetupLink::class);
        app(RoleSetup::class)->save([]);
        $token = $links->issue();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect();
        $grant = session(RoleSetupLink::SESSION_KEY);
        app(RoleSetup::class)->save([]);
        $this->assertFalse($links->allows($grant));
        $this->get('/cognito/role-setup')->assertForbidden();
    }

    public function test_administrator_save_revokes_an_unopened_setup_link(): void
    {
        $links = app(RoleSetupLink::class);
        $token = $links->issue();
        $this->administrator();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertRedirect();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertForbidden();
        $this->get('/cognito/role-setup')->assertOk();
    }

    public function test_setup_is_denied_without_the_host_gate_even_for_authenticated_users(): void
    {
        $this->get('/cognito/role-setup')->assertForbidden();
        $user = FeatureUser::create(['name' => 'User', 'email' => 'user@example.test', 'password' => 'password']);
        $this->actingAs($user);
        foreach (['/cognito/role-setup', '/cognito/role-setup/publish', '/cognito/role-setup/seed'] as $url) {
            $this->post($url)->assertForbidden();
        }
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->assertSame(0, Role::count());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_administrator_can_publish_and_seed_explicitly_without_overwriting_files(): void
    {
        $this->administrator();
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Prepare database')->assertSee('Save setup and role mapping');
        $this->assertSame(0, Role::count());
        $this->post('/cognito/role-setup/seed')->assertStatus(422);
        $this->post('/cognito/role-setup/publish')->assertRedirect();
        $file = database_path('seeders/RoleSeeder.php');
        file_put_contents($file, "\n// Host customisation\n", FILE_APPEND);
        $this->post('/cognito/role-setup/publish')->assertRedirect();
        $this->assertStringContainsString('Host customisation', file_get_contents($file));
        $this->post('/cognito/role-setup/seed')->assertRedirect();
        $ids = Role::pluck('id')->all();
        $this->post('/cognito/role-setup/seed')->assertRedirect();
        $this->assertCount(12, $ids);
        $this->assertSame($ids, Role::pluck('id')->all());
    }

    public function test_saved_mapping_is_persistent_and_used_by_role_rules_on_future_signins(): void
    {
        $user = $this->administrator();
        Role::create(['name' => 'learner', 'guard_name' => 'web']);
        $this->post('/cognito/role-setup', ['mappings' => [['source' => 'student', 'targets' => ['learner']]]])->assertRedirect();
        $this->assertSame(['student' => ['learner']], (new RoleSetup)->saved()['map']);
        $this->assertTrue(app(Settings::class)->get('roles.enabled'));
        $this->assertFalse(app(RoleSetup::class)->pending());
        $this->assertFalse($user->hasRole('learner'));
        $identity = new VerifiedIdentity(['iss' => 'https://issuer.example', 'sub' => 'subject', 'custom:user_role' => 'student']);
        app(RoleRules::class)->apply($user, $identity);
        $this->assertTrue($user->fresh()->hasRole('learner'));
    }

    public function test_mapping_rejects_missing_wrong_guard_and_privileged_roles(): void
    {
        $this->administrator();
        Role::create(['name' => 'administrator', 'guard_name' => 'web']);
        Role::create(['name' => 'editor', 'guard_name' => 'api']);
        foreach (['missing', 'administrator', 'editor'] as $role) {
            $this->postJson('/cognito/role-setup', ['mappings' => [['source' => 'student', 'targets' => [$role]]]])->assertUnprocessable();
        }
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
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
        $this->post('/cognito/role-setup', ['mappings_present' => '1', 'sync' => [
            'enabled' => '1', 'region' => 'eu-west-2', 'pool_id' => 'eu-west-2_TEST',
            'roles' => '1', 'role_attribute' => 'custom:user_role',
        ]])->assertRedirect()->assertSessionHasErrors('mappings');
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
