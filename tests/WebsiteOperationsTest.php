<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Services\LocalUserSync;
use RSL\LaravelCognito\Services\RoleSetup;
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

    public function test_local_guest_can_review_and_apply_only_role_setup_migrations(): void
    {
        $this->app->instance('env', 'local');
        $this->app->useStoragePath($this->directory.'/storage');
        $this->app->useDatabasePath($this->directory.'/database');
        $this->app->useConfigPath($this->directory.'/config');
        config(['cognito.setup.public_access' => true]);
        mkdir(database_path('migrations'), 0700, true);
        file_put_contents(database_path('migrations/2026_12_03_000000_unrelated_host_change.php'), '<?php throw new RuntimeException("Unrelated migration should not run");');
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();

        $this->get('/cognito/role-setup')->assertOk()
            ->assertSee('Prepare database')->assertSee('Pending setup migrations')
            ->assertSee('2026_12_01_000001_create_cognito_identities')->assertDontSee('unrelated_host_change');
        $payload = ['migration_plan' => app(WebsiteMigrations::class)->plan()['fingerprint']];
        $this->post('/cognito/role-setup/initialize', $payload)->assertStatus(419);
        $this->post('/cognito/role-setup/initialize', ['_token' => session()->token(), 'migration_plan' => str_repeat('0', 64)])
            ->assertRedirect('/cognito/role-setup')->assertSessionHasErrors('setup');
        $this->assertFalse(Schema::hasTable('roles'));
        $this->post('/cognito/role-setup/initialize', $payload + ['_token' => session()->token()])
            ->assertRedirect('/cognito/role-setup')->assertSessionHasNoErrors();
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertTrue(Schema::hasTable('cognito_identities'));
        $this->assertDatabaseCount('roles', 0);
        $this->get('/cognito/role-setup')->assertOk()
            ->assertSee('Database setup done')->assertSee('id="new-cognito-role"', false)->assertDontSee('Prepare database');
        $this->assertGuest();
    }

    private function inline(): void
    {
        $this->app->useStoragePath($this->directory.'/storage');
        Queue::fake();
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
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
