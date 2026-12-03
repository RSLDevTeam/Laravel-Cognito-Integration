<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Services\LocalUserSync;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
use RSL\LaravelCognito\Services\SyncSetup;
use RSL\LaravelCognito\Services\WebsiteMigrations;
use Spatie\Permission\PermissionServiceProvider;

final class WebsiteOperationsTest extends TestCase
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
        $this->app->useConfigPath($this->directory.'/config');
        mkdir(database_path('migrations'), 0700, true);
        mkdir(config_path(), 0700, true);
        copy(__DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php', database_path('migrations/2026_12_01_000000_create_users.php'));
        (new PermissionServiceProvider($this->app))->boot();
        (new CognitoServiceProvider($this->app))->boot();
        app(RoleSetupLink::class)->ensureForVersion(app(RoleSetup::class)->version());
        $this->get('/cognito/setup')->assertRedirect();
        Queue::fake();
    }

    public function test_installer_can_prepare_and_apply_reviewed_migrations_without_losing_access(): void
    {
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Prepare database')->assertSee('Do you want to sync users with Cognito?');
        $this->assertFalse(Schema::hasTable('users'));
        $this->post('/cognito/role-setup/prepare')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFileDoesNotExist(database_path('seeders/RoleSeeder.php'));
        $this->assertNotEmpty(glob(database_path('migrations/*create_permission_tables.php')));
        $this->assertFalse(Schema::hasTable('roles'));
        $this->get('/cognito/role-setup')->assertOk();
        $plan = app(WebsiteMigrations::class)->plan();
        $this->post('/cognito/role-setup/migrate', ['migration_plan' => $plan['fingerprint']])->assertRedirect()->assertSessionHasNoErrors();
        foreach (['users', 'roles', 'cognito_identities', 'cognito_sync_audits'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertSame([], app(WebsiteMigrations::class)->plan()['files']);
        $this->get('/cognito/role-setup')->assertOk();
        $this->post('/cognito/role-setup/migrate', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_changed_migration_plan_is_rejected_before_any_database_changes(): void
    {
        $plan = app(WebsiteMigrations::class)->plan();
        file_put_contents(database_path('migrations/2026_12_01_000000_create_users.php'), "\n// Changed after review\n", FILE_APPEND);
        $this->post('/cognito/role-setup/migrate', ['migration_plan' => $plan['fingerprint']])->assertRedirect()->assertSessionHasErrors('migrations');
        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_database_setup_keeps_roles_empty_and_leaves_setup_open(): void
    {
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Prepare database')->assertDontSee('>Prepare role support<', false)->assertDontSee('>Run these migrations<', false);
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFileDoesNotExist(database_path('seeders/RoleSeeder.php'));
        foreach (['users', 'roles', 'cognito_identities', 'cognito_sync_audits'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertSame(0, DB::table('roles')->count());
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Content editor'])->assertOk()->assertJsonPath('name', 'Content editor');
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Content editor'])->assertOk();
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Administrator'])->assertUnprocessable();
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Course reader'])->assertOk();
        $this->assertSame(2, DB::table('roles')->count());
        $roles = DB::table('roles')->pluck('id', 'name')->all();
        $this->assertTrue(app(RoleSetupLink::class)->installerPending());
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($roles, DB::table('roles')->pluck('id', 'name')->all());
        $this->get('/cognito/role-setup')->assertOk();
    }

    public function test_combined_action_rejects_a_stale_plan_before_publishing(): void
    {
        $plan = app(WebsiteMigrations::class)->plan();
        file_put_contents(database_path('migrations/2026_12_01_000000_create_users.php'), "\n// Changed after review\n", FILE_APPEND);
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => $plan['fingerprint']])->assertRedirect()->assertSessionHasErrors('migrations');
        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFileDoesNotExist(database_path('seeders/RoleSeeder.php'));
    }

    public function test_combined_action_does_not_seed_when_migration_fails(): void
    {
        file_put_contents(database_path('migrations/2026_12_31_235959_fails.php'), '<?php return new class extends \\Illuminate\\Database\\Migrations\\Migration { public function up(): void { throw new \\RuntimeException("migration-failed"); } };');
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasErrors('migrations');
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertSame(0, DB::table('roles')->count());
        $this->assertTrue(app(RoleSetupLink::class)->installerPending());
    }

    public function test_database_setup_does_not_execute_an_existing_application_seeder(): void
    {
        mkdir(database_path('seeders'), 0700, true);
        file_put_contents(database_path('seeders/RoleSeeder.php'), '<?php namespace Database\\Seeders; class RoleSeeder extends \\Illuminate\\Database\\Seeder { public function run(): void { throw new \\RuntimeException("private-seeder-details"); } }');
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertSame([], app(WebsiteMigrations::class)->plan()['files']);
        $this->assertTrue(app(RoleSetupLink::class)->installerPending());
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Database setup complete')->assertDontSee('Prepare database')->assertSee('Add role mapping');
        $this->get('/cognito/role-setup')->assertOk()->assertDontSee('Prepare database');
    }

    public function test_combined_action_does_not_run_an_unreviewed_application_migration_added_during_preparation(): void
    {
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, "name = 'roles'")) {
                file_put_contents(database_path('migrations/2026_12_31_235959_added_during_preparation.php'), '<?php return new class extends \\Illuminate\\Database\\Migrations\\Migration { public function up(): void {} };');
            }
        });
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasErrors('migrations');
        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_preparation_and_migrations_close_after_setup_is_saved(): void
    {
        app(RoleSetup::class)->save([]);
        $this->withSession([RoleSetupLink::SESSION_KEY => null]);
        $this->post('/cognito/role-setup/prepare')->assertForbidden();
        $this->post('/cognito/role-setup/initialize', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertForbidden();
        $this->post('/cognito/role-setup/migrate', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertForbidden();
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Unauthorized'])->assertForbidden();
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFileDoesNotExist(database_path('seeders/RoleSeeder.php'));
    }

    public function test_failed_migration_keeps_completed_changes_and_does_not_expose_exception_details(): void
    {
        $name = '2026_12_31_235959_failing_change';
        file_put_contents(database_path('migrations/'.$name.'.php'), '<?php return new class extends \\Illuminate\\Database\\Migrations\\Migration { public function up(): void { throw new \\RuntimeException("private-database-connection-details"); } };');
        $this->post('/cognito/role-setup/migrate', ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']])->assertRedirect()->assertSessionHasErrors('migrations');
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertSame([$name], array_keys(app(WebsiteMigrations::class)->plan()['files']));
        $this->get('/cognito/role-setup')->assertOk()->assertDontSee('private-database-connection-details')->assertSee('Some earlier changes may have completed');
    }

    private function inline(): void
    {
        (require database_path('migrations/2026_12_01_000000_create_users.php'))->up();
        $options = app(SyncSetup::class)->prepare(['enabled' => true, 'region' => 'eu-west-2', 'pool_id' => 'eu-west-2_TEST', 'registration' => true, 'profile' => true, 'roles' => false, 'role_attribute' => 'custom:user_role', 'execution' => 'request'], []);
        app(RoleSetup::class)->save([], $options);
        (new CognitoServiceProvider($this->app))->boot();
    }

    public function test_request_sync_runs_only_after_commit_and_never_on_rollback_or_in_a_queue(): void
    {
        $this->inline();
        $fake = new class
        {
            public array $calls = [];

            public function sync(string $id, string $kind): void
            {
                $this->calls[] = [$id, $kind];
            }
        };
        $this->app->instance(LocalUserSync::class, $fake);
        DB::beginTransaction();
        $user = FeatureUser::create(['name' => 'New', 'email' => 'new@example.test', 'password' => 'password']);
        $this->assertSame([], $fake->calls);
        DB::commit();
        $this->assertSame([[(string) $user->id, 'registration']], $fake->calls);
        DB::beginTransaction();
        $user->update(['name' => 'Rolled back']);
        DB::rollBack();
        $this->assertCount(1, $fake->calls);
        $user->refresh()->update(['name' => 'Saved']);
        $this->assertCount(2, $fake->calls);
        $this->assertSame('profile', $fake->calls[1][1]);
        Queue::assertNothingPushed();
    }

    public function test_request_sync_failure_keeps_local_changes_and_logs_no_exception_details(): void
    {
        $this->inline();
        Log::spy();
        $this->app->instance(LocalUserSync::class, new class
        {
            public function sync(string $id, string $kind): void
            {
                throw new \RuntimeException('private-credential-and-profile-details');
            }
        });
        $user = FeatureUser::create(['name' => 'Saved', 'email' => 'saved@example.test', 'password' => 'password']);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Saved']);
        Log::shouldHaveReceived('warning')->once()->with('Cognito sync during request failed. The local change was retained; no background retry was scheduled.', ['local_user_id' => (string) $user->id, 'kind' => 'registration']);
        Queue::assertNothingPushed();
    }
}
