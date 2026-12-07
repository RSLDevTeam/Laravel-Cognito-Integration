<?php

namespace RSL\LaravelCognito\Tests;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use RSL\LaravelCognito\Auth\SyncAdminAuthorization;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Jobs\SyncUser;
use RSL\LaravelCognito\Services\CognitoAdminService;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncSetup;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

final class SyncSetupTest extends TestCase
{
    private const ACCESS = 'AKIAAAAAAAAAAAAAAAAA';

    private const SECRET = 'secretKeyForTestingOnly01234567890123456789';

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
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        (require __DIR__.'/../vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();
        Queue::fake();
        Role::firstOrCreate(['name' => 'learner', 'guard_name' => 'web']);
        $admin = FeatureUser::create(['name' => 'Admin', 'email' => 'sync-admin@example.test', 'password' => 'password']);
        Gate::define('cognito-manage-role-setup', fn (FeatureUser $user) => $user->is($admin));
        $this->actingAs($admin);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'mappings' => [['source' => 'student', 'targets' => ['learner']]],
            'sync' => ['enabled' => true, 'region' => 'eu-west-2', 'pool_id' => 'eu-west-2_TEST', 'registration' => true, 'profile' => true, 'roles' => true, 'role_attribute' => 'custom:user_role'],
            'aws_access_key' => self::ACCESS, 'aws_secret_key' => self::SECRET,
        ], $overrides);
    }

    public function test_administrator_can_save_encrypted_credentials_and_sdk_uses_them_without_config_changes(): void
    {
        $this->get('/cognito/role-setup')->assertOk()->assertSee('AWS credentials')->assertSee('Sync triggers')->assertSee('custom:user_role');
        $this->post('/cognito/role-setup', $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $raw = file_get_contents(app(RoleSetup::class)->path());
        $this->assertStringNotContainsString(self::ACCESS, $raw);
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertSame(0600, fileperms(app(RoleSetup::class)->path()) & 0777);
        $this->assertSame(['key' => self::ACCESS, 'secret' => self::SECRET], app(SyncSetup::class)->credentials());
        $this->assertStringNotContainsString(self::SECRET, var_export(config('cognito'), true));
        $this->assertInstanceOf(SyncAdminAuthorization::class, app(AdminAuthorization::class));
        $admin = app(CognitoAdminService::class);
        $client = (new \ReflectionProperty($admin, 'client'))->getValue($admin);
        $this->assertInstanceOf(CognitoIdentityProviderClient::class, $client);
        $this->assertSame(self::ACCESS, $client->getCredentials()->wait()->getAccessKeyId());
        $this->assertSame(self::SECRET, $client->getCredentials()->wait()->getSecretKey());
        $this->get('/cognito/role-setup')->assertSee('Credentials are already saved')->assertDontSee(self::ACCESS)->assertDontSee(self::SECRET);
    }

    public function test_saved_switches_enable_registration_profile_and_role_events_on_next_boot(): void
    {
        $this->post('/cognito/role-setup', $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        (new CognitoServiceProvider($this->app))->boot();
        $user = FeatureUser::create(['name' => 'New', 'email' => 'new@example.test', 'password' => 'password']);
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->kind === 'registration');
        $user->update(['name' => 'Changed']);
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->kind === 'profile');
        Role::firstOrCreate(['name' => 'learner', 'guard_name' => 'web']);
        $user->assignRole('learner');
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->kind === 'roles');
        $this->assertFalse(app(Settings::class)->get('admin.features.set_password'));
        $this->assertFalse(app(Settings::class)->get('admin.features.delete_identity'));
    }

    public function test_master_switch_disables_all_sync_without_discarding_individual_preferences(): void
    {
        $this->post('/cognito/role-setup', $this->payload(['sync' => ['enabled' => false]]))->assertRedirect()->assertSessionHasNoErrors();
        foreach (['registration', 'profile', 'roles'] as $kind) {
            $this->assertFalse(app(Settings::class)->get('sync.'.$kind));
        }
        $this->assertTrue(app(SyncSetup::class)->form()['registration']);
    }

    public function test_blank_keys_preserve_credentials_and_explicit_removal_uses_default_aws_identity(): void
    {
        $this->post('/cognito/role-setup', $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $encrypted = app(SyncSetup::class)->options()['credentials'];
        $this->post('/cognito/role-setup', $this->payload(['aws_access_key' => '', 'aws_secret_key' => '']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($encrypted, app(SyncSetup::class)->options()['credentials']);
        $replacement = str_repeat('b', 40);
        $this->post('/cognito/role-setup', $this->payload(['aws_secret_key' => $replacement]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame($encrypted, app(SyncSetup::class)->options()['credentials']);
        $this->assertSame($replacement, app(SyncSetup::class)->credentials()['secret']);
        $this->post('/cognito/role-setup', $this->payload(['aws_access_key' => '', 'aws_secret_key' => '', 'sync' => ['clear_credentials' => true]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(app(SyncSetup::class)->credentials());
    }

    public function test_validation_failures_do_not_flash_credentials(): void
    {
        $payload = $this->payload(['sync' => ['role_attribute' => 'email']]);
        $this->post('/cognito/role-setup', $payload)->assertRedirect()->assertSessionHasErrors();
        $this->assertNull(session()->getOldInput('aws_access_key'));
        $this->assertNull(session()->getOldInput('aws_secret_key'));
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->get('/cognito/role-setup')->assertOk()->assertDontSee(self::SECRET)->assertDontSee(self::ACCESS);
        $this->postJson('/cognito/role-setup', $this->payload(['sync' => ['pool_id' => 'us-east-1_WRONG']]))->assertUnprocessable()->assertDontSee(self::SECRET);
        $this->postJson('/cognito/role-setup', $this->payload(['aws_secret_key' => '']))->assertUnprocessable();
        $this->postJson('/cognito/role-setup', $this->payload(['sync' => ['region' => null, 'pool_id' => null]]))->assertUnprocessable();
    }

    public function test_corrupted_encrypted_credentials_fail_closed_instead_of_using_another_identity(): void
    {
        $this->post('/cognito/role-setup', $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $document = app(RoleSetup::class)->saved();
        $document['sync_settings']['credentials'] = 'tampered-ciphertext';
        file_put_contents(app(RoleSetup::class)->path(), json_encode($document));
        $this->expectException(DecryptException::class);
        app(CognitoAdminService::class);
    }

    public function test_custom_role_attribute_and_connection_settings_override_cached_environment_values(): void
    {
        $this->post('/cognito/role-setup', $this->payload(['sync' => ['region' => 'us-east-1', 'pool_id' => 'us-east-1_NEW', 'role_attribute' => 'custom:app_roles', 'registration' => false, 'profile' => false]]))->assertRedirect()->assertSessionHasNoErrors();
        $settings = app(Settings::class);
        $this->assertSame('us-east-1', $settings->get('region'));
        $this->assertSame('us-east-1_NEW', $settings->get('pool_id'));
        $this->assertSame('custom:app_roles', $settings->get('sync.role_attribute'));
        $this->assertFalse($settings->get('sync.registration'));
        $this->assertFalse($settings->get('sync.profile'));
        $this->assertTrue($settings->get('sync.roles'));
        $this->assertSame(['custom:app_roles'], $settings->get('admin.update_attributes'));
        // Values remain runtime overrides; Laravel's serializable config has no decrypted keys.
        $this->assertSame('eu-west-2', config('cognito.region'));
        $this->assertStringNotContainsString(self::ACCESS, var_export(config()->all(), true));
    }
}
