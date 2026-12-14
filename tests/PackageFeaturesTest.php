<?php

namespace RSL\LaravelCognito\Tests;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Auth\EloquentUserResolver;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Jobs\SyncUser;
use RSL\LaravelCognito\Services\CognitoAdminService;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\LocalUserSync;
use RSL\LaravelCognito\Services\PasswordManager;
use RSL\LaravelCognito\Services\Settings;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

final class PackageFeaturesTest extends TestCase
{
    private array $commands = [];

    protected function getPackageProviders($app): array
    {
        return [PermissionServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set([
            'auth.providers.users.model' => FeatureUser::class,
            'cognito.provisioning.model' => FeatureUser::class,
            'cognito.provisioning.create_users' => true,
            'cognito.provisioning.columns.disabled' => 'disabled',
            'cognito.user_resolver' => EloquentUserResolver::class,
            'cognito.password.enabled' => true,
            'cognito.migration.enabled' => true,
            'cognito.migration.secret' => str_repeat('migration-secret-', 3),
            'cognito.roles.map' => ['writer' => 'editor', 'manager' => 'admin'],
            'cognito.roles.enabled' => true,
            'cognito.roles.preserve' => ['ADMIN'],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
        (require __DIR__.'/../vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();
        foreach (['editor', 'admin', 'local-only'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'web']);
        }
        Route::middleware(['web', 'cognito'])->get('/private', fn () => 'private')->name('private');
        Route::middleware(['web', 'cognito'])->get('/public', fn () => 'public')->name('public.home');
    }

    public function test_recent_cognito_authentication_from_another_pool_cannot_authorize_password_changes(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $proof = ['user' => (string) $user->id, 'guard' => 'web', 'issuer' => 'https://another-pool.example'];
        $this->withSession(['cognito.authenticated' => $proof, 'cognito.recent_at' => time()])->getJson('/cognito/password')->assertForbidden();
        $proof['issuer'] = app(Settings::class)->issuer();
        $this->withSession(['cognito.authenticated' => $proof, 'cognito.recent_at' => time()])->getJson('/cognito/password')->assertOk();
    }

    private function identity(array $claims = []): VerifiedIdentity
    {
        return new VerifiedIdentity(array_replace($this->claims(), ['name' => 'Test User'], $claims));
    }

    private function user(): FeatureUser
    {
        return FeatureUser::create(['name' => 'Local', 'email' => 'local@example.test', 'password' => 'local-password', 'email_verified_at' => now()]);
    }

    private function admin(array $responses): void
    {
        config(['cognito.admin.enabled' => true, 'cognito.admin.features.create' => true, 'cognito.admin.features.update' => true, 'cognito.admin.features.set_password' => true, 'cognito.admin.create_attributes' => ['email', 'name'], 'cognito.admin.update_attributes' => ['email', 'name', 'custom:user_role']]);
        $handler = new MockHandler;
        foreach ($responses as $response) {
            $handler->append($response instanceof \Throwable ? $response : new Result($response));
        }
        $client = new CognitoIdentityProviderClient(['version' => 'latest', 'region' => 'eu-west-2', 'credentials' => ['key' => 'fake', 'secret' => 'fake'], 'retries' => 0, 'handler' => function ($command, $request) use ($handler) {
            $this->commands[] = $command;

            return $handler($command, $request);
        }]);
        $authorization = new class implements AdminAuthorization
        {
            public function authorize(string $action, string $username): void {}

            public function audit(string $action, string $username, array $context): void {}
        };
        $this->app->instance(CognitoAdminService::class, new CognitoAdminService($client, $this->app->make(Settings::class), $authorization));
    }

    private function remote(string $username = 'immutable-user', string $email = 'local@example.test'): array
    {
        return ['Username' => $username, 'Enabled' => true, 'UserStatus' => 'CONFIRMED', 'UserAttributes' => [['Name' => 'sub', 'Value' => $this->claims()['sub']], ['Name' => 'email', 'Value' => $email]]];
    }

    public function test_configurable_provisioning_maps_spatie_roles_without_granting_privileged_roles(): void
    {
        $resolver = $this->app->make(EloquentUserResolver::class);
        $user = $resolver->resolve($this->identity(['custom:user_role' => ' writer, manager ']));
        $this->assertTrue($user->hasRole('editor'));
        $this->assertFalse($user->hasRole('admin'));
        $user->assignRole('admin', 'local-only');
        $hash = $user->password;
        $again = $resolver->resolve($this->identity(['email' => 'changed@example.test', 'email_verified' => false, 'cognito:username' => 'renamed']));
        $this->assertSame($user->id, $again->id);
        $this->assertSame($hash, $again->password);
        $this->assertSame('changed@example.test', $again->email);
        $this->assertNull($again->email_verified_at);
        $this->assertFalse($again->hasRole('editor'));
        $this->assertTrue($again->hasAllRoles(['admin', 'local-only']));
    }

    #[DataProvider('blockedRoles')]
    public function test_blocked_roles_are_exact_case_sensitive_trimmed_and_checked_before_writes(string $claim, bool $blocked): void
    {
        config(['cognito.blocked_roles' => ['Suspended']]);
        try {
            $user = $this->app->make(EloquentUserResolver::class)->resolve($this->identity(['custom:user_role' => $claim]));
            $this->assertFalse($blocked);
            $this->assertTrue($user->exists);
        } catch (CognitoException $e) {
            $this->assertTrue($blocked);
            $this->assertSame('blocked_role', $e->reason);
            $this->assertSame(0, FeatureUser::count());
            $this->assertSame(0, DB::table('cognito_identities')->count());
        }
    }

    public static function blockedRoles(): array
    {
        return [['Suspended', true], [' writer, Suspended , other ', true], ['suspended', false], ['SuspendedOther', false], ['', false]];
    }

    public function test_blocked_existing_user_is_not_updated(): void
    {
        $resolver = $this->app->make(EloquentUserResolver::class);
        $user = $resolver->resolve($this->identity());
        config(['cognito.blocked_roles' => ['blocked']]);
        try {
            $resolver->resolve($this->identity(['custom:user_role' => 'blocked', 'email' => 'changed@example.test']));
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('blocked_role', $e->reason);
            $this->assertSame('user@example.test', $user->fresh()->email);
        }
    }

    #[DataProvider('verificationStates')]
    public function test_existing_email_is_never_automatically_linked(bool $verified): void
    {
        $this->user();
        $this->expectExceptionMessage('account_link_required');
        try {
            $this->app->make(EloquentUserResolver::class)->resolve($this->identity(['email' => 'local@example.test', 'email_verified' => $verified]));
        } finally {
            $this->assertSame(0, DB::table('cognito_identities')->count());
        }
    }

    public static function verificationStates(): array
    {
        return [[true], [false]];
    }

    public function test_configurable_claims_and_disabled_accounts(): void
    {
        config(['cognito.provisioning.claims.name' => 'custom:display', 'cognito.provisioning.claims.email' => 'custom:email']);
        $resolver = $this->app->make(EloquentUserResolver::class);
        $identity = $this->identity(['custom:display' => 'Display', 'custom:email' => 'other@example.test']);
        $user = $resolver->resolve($identity);
        $this->assertSame('Display', $user->name);
        $this->assertSame('other@example.test', $user->email);
        $this->assertNull($user->email_verified_at);
        $user->update(['disabled' => true]);
        $this->expectExceptionMessage('local_account_disabled');
        $resolver->resolve($identity);
    }

    public function test_cognito_middleware_requires_cognito_proof_and_honours_public_exceptions(): void
    {
        $this->getJson('/private')->assertUnauthorized();
        $this->get('/private?tab=one')->assertRedirect('/cognito/login');
        $this->assertSame('/private?tab=one', session('url.intended'));
        $user = $this->user();
        $this->actingAs($user)->getJson('/private')->assertUnauthorized();
        $this->withSession(['cognito.authenticated' => ['user' => (string) $user->id, 'guard' => 'web']])->get('/private')->assertOk();
        config(['cognito.public_routes' => ['public.*']]);
        $this->app['auth']->forgetGuards();
        $this->get('/public')->assertOk();
    }

    private function migration(string $path, array $data, int $offset = 0, ?string $signature = null, ?string $rawOverride = null): TestResponse
    {
        $timestamp = (string) ($this->app->make(ClockInterface::class)->now()->getTimestamp() + $offset);
        $body = json_encode($data);
        $signature ??= hash_hmac('sha256', $timestamp.'.'.$body, config('cognito.migration.secret'));

        return $this->call('POST', '/api/cognito-migrate/v1/'.$path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COGNITO_MIGRATE_TIMESTAMP' => $timestamp, 'HTTP_X_COGNITO_MIGRATE_SIGNATURE' => $signature], $rawOverride ?? $body);
    }

    public function test_migration_verifies_existing_hash_and_exposes_only_allowlisted_identity_fields(): void
    {
        $user = $this->user();
        $this->migration('verify', ['username' => $user->email, 'password' => 'local-password'])->assertOk()->assertExactJson(['ok' => true, 'user' => ['id' => (string) $user->id, 'email' => $user->email, 'email_verified' => true, 'name' => $user->name]])->assertDontSee($user->password);
        $this->migration('verify', ['username' => $user->email, 'password' => 'wrong'])->assertUnauthorized()->assertExactJson(['ok' => false, 'error' => 'invalid_credentials']);
        $this->migration('verify', ['username' => 'missing@example.test', 'password' => 'wrong'])->assertUnauthorized();
        $this->migration('lookup', ['username' => $user->email])->assertOk()->assertDontSee('password');
        $this->migration('lookup', ['username' => 'missing@example.test'])->assertNotFound();
    }

    public function test_migration_rejects_stale_future_uppercase_invalid_and_tampered_signatures(): void
    {
        $this->user();
        $data = ['username' => 'local@example.test'];
        foreach ([-301, 301] as $offset) {
            $this->migration('lookup', $data, $offset)->assertUnauthorized();
        }
        $this->migration('lookup', $data, signature: str_repeat('A', 64))->assertUnauthorized();
        $this->migration('lookup', $data, signature: str_repeat('0', 64))->assertUnauthorized();
        $this->migration('lookup', $data, rawOverride: '{"username": "local@example.test"}')->assertUnauthorized();
        $this->postJson('/api/cognito-migrate/v1/lookup', $data)->assertUnauthorized();
        config(['cognito.migration.secret' => '']);
        $this->postJson('/api/cognito-migrate/v1/lookup', $data)->assertStatus(503);
    }

    public function test_migration_rate_limit_and_disabled_accounts(): void
    {
        $user = $this->user();
        $user->update(['disabled' => true]);
        config(['cognito.migration.requests_per_minute' => 2]);
        $this->migration('verify', ['username' => $user->email, 'password' => 'local-password'])->assertUnauthorized();
        $this->migration('lookup', ['username' => $user->email])->assertNotFound();
        $this->migration('lookup', ['username' => $user->email])->assertStatus(429);
    }

    public function test_password_form_requires_authentication_recent_proof_csrf_and_confirmation(): void
    {
        $this->get('/cognito/password')->assertRedirect('/cognito/login');
        $this->getJson('/cognito/password')->assertUnauthorized();
        $user = $this->user();
        $this->actingAs($user)->getJson('/cognito/password')->assertForbidden();
        $this->get('/cognito/password')->assertRedirect('/cognito/reauthenticate');
        $response = $this->get('/cognito/reauthenticate')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('login', $query['prompt']);
        $this->assertSame('0', $query['max_age']);
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/cognito/password')->assertOk()->assertSee('password_confirmation');
        $this->postJson('/cognito/password', ['password' => 'new-value', 'password_confirmation' => 'different'])->assertUnprocessable();
        $this->app['env'] = 'production';
        $this->post('/cognito/password', ['password' => 'new-value', 'password_confirmation' => 'new-value'])->assertStatus(419);
    }

    public function test_password_change_uses_stored_subject_ignores_browser_identity_and_enforces_pool_policy(): void
    {
        $user = $this->user();
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = $this->remote();
        $this->admin([['Users' => [$remote]], $remote, $remote, []]);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->postJson('/cognito/password', ['password' => 'new-value', 'password_confirmation' => 'new-value', 'username' => 'victim', 'subject' => 'victim'])->assertOk();
        $command = end($this->commands);
        $this->assertSame('AdminSetUserPassword', $command->getName());
        $this->assertSame('immutable-user', $command['Username']);
        $this->assertSame('new-value', $command['Password']);
        $this->assertTrue($command['Permanent']);
        $this->assertTrue(Hash::check('local-password', $user->fresh()->password));
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
        $this->assertSame('sub = "'.$this->claims()['sub'].'"', $this->commands[0]['Filter']);
    }

    public function test_password_policy_errors_are_safe_and_legacy_linking_is_disabled_by_default(): void
    {
        $user = $this->user();
        $this->admin([]);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->postJson('/cognito/password', ['password' => 'new-value', 'password_confirmation' => 'new-value'])->assertUnprocessable()->assertDontSee('new-value');
        $this->assertSame([], $this->commands);
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = $this->remote();
        $this->admin([['Users' => [$remote]], $remote, $remote, new AwsException('sensitive AWS text', new Command('AdminSetUserPassword'), ['code' => 'InvalidPasswordException'])]);
        $this->postJson('/cognito/password', ['password' => 'new-value', 'password_confirmation' => 'new-value'])->assertUnprocessable()->assertSee('password-history policy')->assertDontSee('sensitive AWS text')->assertDontSee('new-value');
    }

    public function test_password_rate_limit_and_stale_confirmation(): void
    {
        $user = $this->user();
        config(['cognito.password.requests_per_minute' => 2]);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time() - 301])->getJson('/cognito/password')->assertForbidden();
        $this->withSession(['auth.password_confirmed_at' => time()])->getJson('/cognito/password')->assertOk();
        $this->postJson('/cognito/password', [])->assertStatus(429);
    }

    public function test_local_registration_profile_sync_are_separate_and_inbound_provisioning_does_not_loop(): void
    {
        Queue::fake();
        $user = $this->user();
        Queue::assertNothingPushed();
        config(['cognito.sync.registration' => true]);
        $other = FeatureUser::create(['name' => 'New', 'email' => 'new@example.test', 'password' => 'local-password']);
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->userId === (string) $other->id && $job->kind === 'registration' && $job->afterCommit === true && $job->connection === 'database');
        $user->update(['name' => 'Changed']);
        Queue::assertPushed(SyncUser::class, 1);
        config(['cognito.sync.profile' => true]);
        $user->update(['name' => 'Changed Again']);
        Queue::assertPushed(SyncUser::class, 2);
        $this->app->make(EloquentUserResolver::class)->resolve($this->identity(['custom:user_role' => 'writer']));
        Queue::assertPushed(SyncUser::class, 2);
    }

    public function test_linked_profile_sync_rechecks_subject_and_never_marks_email_verified(): void
    {
        $user = $this->user();
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        config(['cognito.sync.profile' => true]);
        $remote = $this->remote(email: 'old@example.test');
        $this->admin([['Users' => [$remote]], $remote, $remote, ['Users' => []], []]);
        $this->app->make(LocalUserSync::class)->sync((string) $user->id, 'profile');
        $command = end($this->commands);
        $this->assertSame('AdminUpdateUserAttributes', $command->getName());
        $this->assertContains(['Name' => 'email_verified', 'Value' => 'false'], $command['UserAttributes']);
        $this->assertNotContains(['Name' => 'email_verified', 'Value' => 'true'], $command['UserAttributes']);
    }

    public function test_registration_retry_recovers_only_its_deterministic_identity(): void
    {
        $user = $this->user();
        config(['cognito.sync.registration' => true]);
        $sync = $this->app->make(LocalUserSync::class);
        $username = $sync->username($user);
        $remote = $this->remote($username);
        // Simulate an earlier remote create succeeding before the local identity insert.
        $this->admin([$remote, $remote, ['Users' => [$remote]], []]);
        $sync->sync((string) $user->id, 'registration');
        $this->assertSame($this->claims()['sub'], DB::table('cognito_identities')->sole()->subject);
        $this->assertNotContains('AdminCreateUser', array_map(fn ($command) => $command->getName(), $this->commands));
        $payload = serialize(new SyncUser((string) $user->id, 'registration'));
        $this->assertStringNotContainsString('local-password', $payload);
        $this->assertSame([10, 60, 180, 600], (new SyncUser('1', 'profile'))->backoff());
    }

    public function test_first_login_redirect_and_real_callback_proof_enable_cognito_middleware(): void
    {
        $this->app->instance(AccessPolicy::class, new class implements AccessPolicy
        {
            public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
            {
                return true;
            }
        });
        config(['cognito.first_login_redirect' => '/welcome']);
        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->withCookie(config('session.cookie'), session()->getId());
        Http::fake(['https://test.auth.*' => Http::response(['id_token' => $this->signed(['nonce' => $query['nonce'], 'name' => 'New User'])]), 'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]])]);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]))->assertRedirect('/welcome');
        $this->assertAuthenticated();
        $this->get('/private')->assertOk();
    }

    public function test_missing_role_rolls_back_user_and_identity(): void
    {
        config(['cognito.roles.map' => ['writer' => 'nonexistent-role']]);
        $this->expectExceptionMessage('mapped_spatie_role_missing');
        try {
            $this->app->make(EloquentUserResolver::class)->resolve($this->identity(['custom:user_role' => 'writer']));
        } finally {
            $this->assertSame(0, FeatureUser::count());
            $this->assertSame(0, DB::table('cognito_identities')->count());
        }
    }

    public function test_spatie_role_changes_queue_role_only_jobs_and_inbound_mapping_does_not_loop(): void
    {
        Queue::fake();
        config(['cognito.sync.roles' => true, 'permission.events_enabled' => true]);
        $user = $this->user();
        $user->assignRole('editor');
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->kind === 'roles');
        Queue::assertPushed(SyncUser::class, 1);
        $this->app->make(EloquentUserResolver::class)->resolve($this->identity(['custom:user_role' => 'writer']));
        Queue::assertPushed(SyncUser::class, 1);
    }

    public function test_role_only_sync_does_not_change_profile_or_create_identity(): void
    {
        $user = $this->user();
        $user->assignRole('editor');
        config(['cognito.sync.roles' => true, 'cognito.roles.map' => [
            'writer' => 'editor', 'manager' => ['editor', 'admin'],
        ]]);
        $this->admin([]);
        $this->app->make(LocalUserSync::class)->sync((string) $user->id, 'roles');
        $this->assertSame([], $this->commands);
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = $this->remote();
        $this->admin([['Users' => [$remote]], $remote, $remote, []]);
        $this->app->make(LocalUserSync::class)->sync((string) $user->id, 'roles');
        $this->assertSame([['Name' => 'custom:user_role', 'Value' => 'writer']], end($this->commands)['UserAttributes']);
    }

    public function test_registration_sync_creates_suppressed_unverified_user_and_links_subject(): void
    {
        $user = $this->user();
        config(['cognito.sync.registration' => true]);
        $sync = $this->app->make(LocalUserSync::class);
        $remote = $this->remote($sync->username($user));
        $missing = fn () => new AwsException('not found', new Command('AdminGetUser'), ['code' => 'UserNotFoundException']);
        $this->admin([$missing(), $missing(), ['Users' => []], ['User' => $remote], $remote, ['Users' => [$remote]], []]);
        $sync->sync((string) $user->id, 'registration');
        $creates = array_values(array_filter($this->commands, fn ($command) => $command->getName() === 'AdminCreateUser'));
        $this->assertCount(1, $creates);
        $this->assertSame('SUPPRESS', $creates[0]['MessageAction']);
        $this->assertSame([['Name' => 'email', 'Value' => $user->email], ['Name' => 'name', 'Value' => $user->name]], $creates[0]['UserAttributes']);
        $this->assertSame($this->claims()['sub'], DB::table('cognito_identities')->sole()->subject);
    }

    public function test_role_sync_does_not_export_unchecked_roles_or_remove_other_projects_roles(): void
    {
        $user = $this->user();
        $user->assignRole('editor', 'admin');
        config([
            'cognito.sync.roles' => true,
            'cognito.roles.map' => ['writer' => 'editor', 'administrator' => 'admin', 'manager' => 'local-only'],
            'cognito.roles.sync_exclusions' => ['administrator'],
        ]);
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = $this->remote();
        $remote['UserAttributes'][] = ['Name' => 'custom:user_role', 'Value' => 'other-project,manager'];
        $this->admin([['Users' => [$remote]], $remote, $remote, []]);
        $this->app->make(LocalUserSync::class)->sync((string) $user->id, 'roles');
        $this->assertSame([['Name' => 'custom:user_role', 'Value' => 'other-project,writer']], end($this->commands)['UserAttributes']);

        $this->commands = [];
        $remote['UserAttributes'][2]['Value'] = 'administrator,other-project,writer';
        $this->admin([['Users' => [$remote]], $remote]);
        $this->app->make(LocalUserSync::class)->sync((string) $user->id, 'roles');
        $this->assertSame(['ListUsers', 'AdminGetUser'], array_map(fn ($command) => $command->getName(), $this->commands));
    }

    public function test_legacy_candidate_requires_explicit_authorization_before_link_or_password_write(): void
    {
        $user = $this->user();
        config(['cognito.password.legacy' => true, 'cognito.password.legacy_authorizer' => DenyLegacyOwnership::class]);
        $this->admin([['Users' => [$this->remote()]]]);
        try {
            $this->app->make(PasswordManager::class)->set($user, 'new-value');
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('fresh_remote_ownership_required', $e->reason);
            $this->assertSame(0, DB::table('cognito_identities')->count());
            $this->assertCount(1, $this->commands);
        }
    }

    public function test_authorized_legacy_candidate_links_but_never_changes_email_verification(): void
    {
        $user = $this->user();
        config(['cognito.password.legacy' => true, 'cognito.password.legacy_authorizer' => ProvenLegacyOwnership::class]);
        $remote = $this->remote();
        $this->admin([['Users' => [$remote]], $remote, []]);
        $this->app->make(PasswordManager::class)->set($user, 'new-value');
        $this->assertSame($this->claims()['sub'], DB::table('cognito_identities')->sole()->subject);
        $this->assertSame(['ListUsers', 'AdminGetUser', 'AdminSetUserPassword'], array_map(fn ($command) => $command->getName(), $this->commands));
    }

    public function test_remote_subject_change_cannot_set_password_on_recreated_username(): void
    {
        $user = $this->user();
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = $this->remote();
        $changed = $this->remote();
        $changed['UserAttributes'][0]['Value'] = '22222222-2222-2222-2222-222222222222';
        $this->admin([['Users' => [$remote]], $remote, $changed]);
        $this->expectExceptionMessage('identity_changed');
        try {
            $this->app->make(PasswordManager::class)->set($user, 'new-value');
        } finally {
            $this->assertNotContains('AdminSetUserPassword', array_map(fn ($command) => $command->getName(), $this->commands));
        }
    }

    public function test_federated_identity_cannot_receive_a_native_password(): void
    {
        $user = $this->user();
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        $remote = $this->remote();
        $remote['UserStatus'] = 'EXTERNAL_PROVIDER';
        $this->admin([['Users' => [$remote]], $remote]);
        $this->expectExceptionMessage('password_action_denied');
        $this->app->make(PasswordManager::class)->set($user, 'new-value');
    }

    public function test_queue_retries_transient_failures_but_fails_permanent_conflicts(): void
    {
        $user = $this->user();
        $this->app->make(LocalUsers::class)->link($user, $this->claims()['sub']);
        config(['cognito.sync.profile' => true]);
        $sync = $this->app->make(LocalUserSync::class);
        foreach (['InternalErrorException' => 'temporary_failure', 'TooManyRequestsException' => 'throttled', 'AccessDeniedException' => 'permission_denied'] as $aws => $reason) {
            $this->admin([new AwsException('private remote message', new Command('ListUsers'), ['code' => $aws])]);
            $job = new SyncUser((string) $user->id, 'profile');
            $queueJob = \Mockery::mock(Job::class);
            if ($reason === 'permission_denied') {
                $queueJob->shouldReceive('fail')->once()->withArgs(fn ($e) => $e instanceof CognitoException && $e->reason === $reason);
            } else {
                $queueJob->shouldNotReceive('fail');
            }
            $job->setJob($queueJob);
            try {
                $job->handle($sync);
                $this->assertSame('permission_denied', $reason);
            } catch (CognitoException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertStringNotContainsString('private remote message', (string) $e);
            }
        }
    }

    public function test_authorized_legacy_creation_records_subject_and_sets_only_remote_password(): void
    {
        $user = $this->user();
        config(['cognito.password.legacy' => true, 'cognito.password.legacy_authorizer' => ProvenLegacyOwnership::class]);
        $remote = $this->remote($this->app->make(LocalUserSync::class)->username($user));
        $missing = fn () => new AwsException('not found', new Command('AdminGetUser'), ['code' => 'UserNotFoundException']);
        $this->admin([['Users' => []], $missing(), $missing(), ['Users' => []], ['User' => $remote], $remote, []]);
        $this->app->make(PasswordManager::class)->set($user, 'new-value');
        $this->assertSame($this->claims()['sub'], DB::table('cognito_identities')->sole()->subject);
        $this->assertSame('AdminSetUserPassword', end($this->commands)->getName());
        $this->assertTrue(Hash::check('local-password', $user->fresh()->password));
    }

    public function test_signed_recent_auth_time_allows_password_form_and_login_clears_old_local_confirmation(): void
    {
        $this->app->instance(AccessPolicy::class, new class implements AccessPolicy
        {
            public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
            {
                return true;
            }
        });
        $now = time();
        $this->app->make(ClockInterface::class)->timestamp = $now;
        $response = $this->withSession(['auth.password_confirmed_at' => $now])->get('/cognito/login');
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->withCookie(config('session.cookie'), session()->getId());
        Http::fake(['https://test.auth.*' => Http::response(['id_token' => $this->signed(['nonce' => $query['nonce'], 'name' => 'User', 'iat' => $now, 'exp' => $now + 300, 'auth_time' => $now])]), 'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]])]);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]))->assertRedirect('/');
        $this->assertSame($now, session('cognito.recent_at'));
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
        $this->get('/cognito/password')->assertOk();
    }

    public function test_password_confirmation_for_another_guard_user_is_not_recent_proof(): void
    {
        $first = $this->user();
        $second = FeatureUser::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'local-password']);
        config(['auth.guards.other' => ['driver' => 'session', 'provider' => 'users'], 'cognito.guard' => 'other']);
        $this->actingAs($second, 'web')->actingAs($first, 'other');
        config(['auth.defaults.guard' => 'web']);
        $this->withSession(['auth.password_confirmed_at' => time()])->getJson('/cognito/password')->assertForbidden();
    }
}
