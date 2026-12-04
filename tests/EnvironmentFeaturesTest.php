<?php

namespace RSL\LaravelCognito\Tests;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RSL\LaravelCognito\Auth\SyncAdminAuthorization;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Jobs\SyncUser;
use RSL\LaravelCognito\Services\CognitoAdminService;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\LocalUserSync;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;
use RSL\LaravelCognito\Support\EnvironmentOptions;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

final class EnvironmentFeaturesTest extends TestCase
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
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
        (require __DIR__.'/../database/migrations/sync/2026_12_02_000002_create_cognito_sync_audits.php')->up();
        (require __DIR__.'/../vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();
        Queue::fake();
    }

    private function environment(array $values): void
    {
        $previous = [];
        foreach ($values as $key => $value) {
            $previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        try {
            config(['cognito' => array_intersect_key(config('cognito'), require __DIR__.'/../config/cognito.php')]);
            $provider = new CognitoServiceProvider($this->app);
            $provider->register();
            $provider->boot();
        } finally {
            foreach ($previous as $key => [$env, $server]) {
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }

    public function test_two_environment_options_enable_roles_sync_and_scoped_administration(): void
    {
        $this->environment(['COGNITO_ROLE_MAP' => '{"staff":"staff"}', 'COGNITO_SYNC_ENABLED' => 'true']);
        $this->assertTrue(config('cognito.roles.enabled'));
        $this->assertTrue(config('cognito.roles.create_mapped'));
        $this->assertFalse(config('cognito.provisioning.create_users'));
        $this->assertTrue(config('cognito.sync.registration'));
        $this->assertTrue(config('cognito.sync.profile'));
        $this->assertTrue(config('cognito.sync.roles'));
        $this->assertTrue(config('cognito.admin.enabled'));
        $this->assertSame(['email', 'name', 'custom:user_role'], config('cognito.admin.update_attributes'));
        $this->assertFalse(config('cognito.admin.features.set_password'));
        $this->assertFalse(config('cognito.admin.features.delete_identity'));
        $this->assertInstanceOf(SyncAdminAuthorization::class, app(AdminAuthorization::class));
        $restored = eval('return '.var_export(config('cognito'), true).';');
        $this->assertSame(config('cognito'), $restored);
    }

    public function test_individual_switches_override_the_master_and_public_pages_use_environment_lists(): void
    {
        $this->environment(['COGNITO_SYNC_ENABLED' => 'true', 'COGNITO_SYNC_REGISTRATION' => 'false', 'COGNITO_SYNC_ROLES' => 'false', 'COGNITO_PUBLIC_PATHS' => '/, about,legal/*', 'COGNITO_PUBLIC_ROUTES' => 'health, public.*']);
        $this->assertFalse(config('cognito.sync.registration'));
        $this->assertTrue(config('cognito.sync.profile'));
        $this->assertFalse(config('cognito.sync.roles'));
        $this->assertFalse(config('cognito.admin.features.create'));
        $this->assertSame(['email', 'name'], config('cognito.admin.update_attributes'));
        $this->assertSame(['/', 'about', 'legal/*'], config('cognito.public_paths'));
        $this->assertSame(['health', 'public.*'], config('cognito.public_routes'));
    }

    public function test_roles_from_env_are_created_only_from_the_map_and_privileged_roles_are_never_granted(): void
    {
        $this->environment(['COGNITO_AUTO_CREATE_USERS' => 'true', 'COGNITO_ROLE_MAP' => '{"staff":"local_staff","power":"admin"}']);
        $identity = new VerifiedIdentity(array_replace($this->claims(), ['custom:user_role' => 'staff,power,unknown']));
        $user = app(UserResolver::class)->resolve($identity);
        $this->assertTrue($user->hasRole('local_staff'));
        $this->assertFalse($user->hasRole('admin'));
        $this->assertFalse(Role::where('name', 'unknown')->exists());
        Queue::assertNothingPushed();
    }

    public function test_privileged_mapping_is_case_insensitive_and_cannot_be_enabled_by_clearing_preserved_roles(): void
    {
        config([
            'cognito.provisioning.create_users' => true,
            'cognito.roles.enabled' => true,
            'cognito.roles.create_mapped' => true,
            'cognito.roles.preserve' => [],
            'cognito.roles.map' => ['power' => ['admin', 'Admin', 'administrator', 'ADMINISTRATOR', 'super_admin']],
        ]);
        $user = app(UserResolver::class)->resolve(new VerifiedIdentity(array_replace($this->claims(), ['custom:user_role' => 'power'])));
        $this->assertSame([], $user->getRoleNames()->all());
        $this->assertSame(0, Role::count());
        $user->assignRole(Role::create(['name' => 'administrator', 'guard_name' => 'web']));
        app(RoleRules::class)->apply($user, new VerifiedIdentity($this->claims()));
        $this->assertTrue($user->fresh()->hasRole('administrator'));
    }

    public function test_blocked_roles_are_checked_in_the_configured_claim(): void
    {
        config(['cognito.roles.claim' => 'custom:membership', 'cognito.blocked_roles' => ['suspended']]);
        $this->expectExceptionMessage('blocked_role');
        app(UserResolver::class)->resolve(new VerifiedIdentity(array_replace($this->claims(), ['custom:membership' => 'suspended'])));
    }

    public function test_inferred_model_role_events_queue_sync_and_inbound_provisioning_does_not_loop(): void
    {
        $this->environment(['COGNITO_AUTO_CREATE_USERS' => 'true', 'COGNITO_ROLE_MAP' => '{"staff":"staff"}', 'COGNITO_SYNC_ENABLED' => 'true']);
        $user = app(UserResolver::class)->resolve(new VerifiedIdentity(array_replace($this->claims(), ['custom:user_role' => 'staff'])));
        Queue::assertNothingPushed();
        $user->removeRole('staff');
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->kind === 'roles' && $job->userId === (string) $user->id);
    }

    public function test_automatic_authorizer_is_not_a_general_administration_bypass(): void
    {
        $this->environment(['COGNITO_SYNC_ENABLED' => 'true']);
        $authorization = app(AdminAuthorization::class);
        foreach (['read', 'list', 'create', 'update', 'set_password', 'delete_identity', 'verify_email'] as $action) {
            try {
                $authorization->authorize($action, 'remote');
                $this->fail();
            } catch (CognitoException $e) {
                $this->assertSame('permission_denied', $e->reason);
            }
        }
        app(SyncContext::class)->outbound('1', function () use ($authorization) {
            foreach (['read', 'list', 'create', 'update'] as $action) {
                $authorization->authorize($action, 'remote');
            }
            $this->expectExceptionMessage('permission_denied');
            $authorization->authorize('set_password', 'remote');
        });
    }

    public function test_sync_scope_is_always_cleared_on_failure(): void
    {
        try {
            app(SyncContext::class)->outbound('1', fn () => throw new \RuntimeException('failed'));
        } catch (\RuntimeException) {
        }
        $this->assertNull(app(SyncContext::class)->outboundUserId());
    }

    public function test_queued_profile_update_uses_default_authorization_and_persists_a_redacted_audit(): void
    {
        $this->environment(['COGNITO_SYNC_ENABLED' => 'true']);
        $user = FeatureUser::create(['name' => 'Local', 'email' => 'local@example.test', 'password' => 'private-password']);
        app(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = ['Username' => 'immutable', 'Enabled' => true, 'UserStatus' => 'CONFIRMED', 'UserAttributes' => [['Name' => 'sub', 'Value' => $this->claims()['sub']], ['Name' => 'email', 'Value' => 'local@example.test']]];
        $mock = new MockHandler;
        foreach ([['Users' => [$remote]], $remote, $remote, ['Users' => [$remote]], []] as $response) {
            $mock->append(new Result($response));
        }
        $client = new CognitoIdentityProviderClient(['region' => 'eu-west-2', 'version' => 'latest', 'credentials' => ['key' => 'fake', 'secret' => 'fake'], 'handler' => $mock, 'retries' => 0]);
        $this->app->instance(CognitoAdminService::class, new CognitoAdminService($client, app(Settings::class), app(AdminAuthorization::class)));
        (new SyncUser((string) $user->id, 'profile'))->handle(app(LocalUserSync::class));
        $audit = DB::table('cognito_sync_audits')->sole();
        $this->assertSame('update', $audit->action);
        $this->assertSame((string) $user->id, $audit->local_user_id);
        $this->assertSame(['email', 'name'], json_decode($audit->attributes, true));
        $this->assertStringNotContainsString('private-password', json_encode($audit));
        $this->assertNull(app(SyncContext::class)->outboundUserId());
    }

    #[DataProvider('invalidMaps')]
    public function test_malformed_environment_mapping_fails_closed(string $json): void
    {
        $this->expectExceptionMessage('invalid_environment_role_map');
        EnvironmentOptions::roleMap($json);
    }

    public static function invalidMaps(): array
    {
        return [['[]'], ['not-json'], ['{"staff":true}'], ['{"staff":[]}'], ['{"staff":[123]}'], ['{"staff,admin":"staff"}']];
    }
}
