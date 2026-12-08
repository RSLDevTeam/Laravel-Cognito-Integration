<?php

namespace RSL\LaravelCognito\Tests;

use Example\Auth\AllowlistedRoleMapper;
use Example\Auth\AuthenticatedAccountLinker;
use Example\Auth\LocalAccessPolicy;
use Example\Models\User;
use Example\Providers\AppServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\RoleSetup;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

final class ExampleIntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PermissionServiceProvider::class, ...parent::getPackageProviders($app), AppServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
    }

    private function identity(array $overrides = []): VerifiedIdentity
    {
        return new VerifiedIdentity(array_replace($this->claims(), $overrides));
    }

    public function test_first_login_stable_subject_profile_change_and_password_preserved(): void
    {
        $resolver = $this->app->make(UserResolver::class);
        $user = $resolver->resolve($this->identity());
        $hash = $user->password;
        $again = $resolver->resolve($this->identity(['email' => 'new@example.test', 'email_verified' => false, 'cognito:username' => 'renamed']));
        $this->assertSame($user->id, $again->id);
        $this->assertSame($hash, $again->password);
        $this->assertSame('new@example.test', $again->email);
        $this->assertNull($again->email_verified_at);
        $this->assertSame(1, DB::table('cognito_identities')->count());
        $this->assertSame(1, User::count());
    }

    public function test_existing_email_is_not_claimed_and_failed_creation_rolls_back(): void
    {
        User::create(['name' => 'Existing', 'email' => 'user@example.test', 'password' => 'owned-password']);
        $this->expectExceptionMessage('account_link_required');
        try {
            $this->app->make(UserResolver::class)->resolve($this->identity());
        } finally {
            $this->assertSame(1, User::count());
            $this->assertSame(0, DB::table('cognito_identities')->count());
        }
    }

    public function test_collision_after_email_change_does_not_reassign_identity(): void
    {
        $resolver = $this->app->make(UserResolver::class);
        $user = $resolver->resolve($this->identity());
        User::create(['name' => 'Another', 'email' => 'taken@example.test', 'password' => 'owned-password']);
        $this->expectExceptionMessage('account_link_or_email_conflict');
        try {
            $resolver->resolve($this->identity(['email' => 'taken@example.test']));
        } finally {
            $this->assertSame('user@example.test', $user->fresh()->email);
        }
    }

    public function test_disabled_and_deleted_accounts_are_never_revived(): void
    {
        $resolver = $this->app->make(UserResolver::class);
        $user = $resolver->resolve($this->identity());
        foreach (['disabled', 'deleted'] as $state) {
            if ($state === 'disabled') {
                $user->update(['disabled' => true]);
            } else {
                $user->delete();
            }
            try {
                $resolver->resolve($this->identity());
                $this->fail();
            } catch (CognitoException $e) {
                $this->assertSame('local_account_disabled', $e->reason);
            }
            $this->assertFalse((new LocalAccessPolicy)->allows($user, $this->identity()));
        }
    }

    public function test_missing_email_has_explicit_host_requirement(): void
    {
        $claims = $this->claims();
        unset($claims['email']);
        $this->expectExceptionMessage('email_required_by_application');
        $this->app->make(UserResolver::class)->resolve(new VerifiedIdentity($claims));
    }

    public function test_database_constraint_prevents_duplicate_identity_and_orphan_user(): void
    {
        $resolver = $this->app->make(UserResolver::class);
        $user = $resolver->resolve($this->identity());
        try {
            DB::transaction(function () {
                $other = User::create(['name' => 'Race', 'email' => 'race@example.test', 'password' => 'secret']);
                DB::table('cognito_identities')->insert(['user_id' => $other->id, 'issuer' => $this->claims()['iss'], 'subject' => $this->claims()['sub']]);
            });
            $this->fail();
        } catch (QueryException) {
            $this->assertSame(1, User::count());
            $this->assertSame($user->id, DB::table('cognito_identities')->sole()->user_id);
        }
    }

    public function test_explicit_linking_requires_ownership_then_prevents_reassignment(): void
    {
        $user = User::create(['name' => 'Owner', 'email' => 'local@example.test', 'password' => 'local-password']);
        $linker = new AuthenticatedAccountLinker;
        try {
            $linker->link($user, $this->identity());
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('authenticated_ownership_required', $e->reason);
        }
        $this->actingAs($user, 'web');
        $linker->link($user, $this->identity());
        $linker->link($user, $this->identity());
        $this->assertSame(1, DB::table('cognito_identities')->count());
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'secret']);
        $this->actingAs($other, 'web');
        $this->expectExceptionMessage('identity_already_owned');
        $linker->link($other, $this->identity());
    }

    public function test_optional_role_mapping_replaces_only_known_mapped_roles_and_does_not_write(): void
    {
        $mapper = new AllowlistedRoleMapper;
        $map = ['editor' => 'local_editor'];
        $this->assertSame(['local_editor'], $mapper->mappedRoles($this->identity(['custom:my_app_role' => 'editor']), 'custom:my_app_role', $map));
        $this->assertSame([], $mapper->mappedRoles($this->identity(['custom:my_app_role' => 'unknown']), 'custom:my_app_role', $map));
        $this->assertSame([], $mapper->mappedRoles($this->identity(['custom:other_app_role' => 'editor']), 'custom:my_app_role', $map));
        Http::assertNothingSent();
    }

    public function test_example_resolver_and_policy_work_in_real_oauth_callback(): void
    {
        $this->app->useStoragePath($this->directory.'/storage');
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_04_091308_create_permission_tables.php')->up();
        $editor = Role::create(['name' => 'local_editor', 'guard_name' => 'web']);
        $this->app->make(RoleSetup::class)->save(['editor' => ['local_editor']]);

        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->withCookie(config('session.cookie'), $this->app['session']->driver()->getId());
        Http::fake(['https://test.auth.*' => Http::response(['id_token' => $this->signed(['nonce' => $params['nonce'], 'custom:user_role' => 'editor'])]), 'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]])]);
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'code']))->assertRedirect('/');
        $this->assertAuthenticated('web');
        $this->assertSame(1, User::count());
        $this->assertSame(1, DB::table('cognito_identities')->count());
        $user = User::sole();
        $this->assertDatabaseHas('model_has_roles', ['model_id' => $user->id, 'role_id' => $editor->id]);

        $localRole = Role::create(['name' => 'local_reviewer', 'guard_name' => 'web']);
        $user->assignRole($localRole);
        $this->app->make(UserResolver::class)->resolve($this->identity());
        $this->assertSame(['local_reviewer'], $user->fresh()->getRoleNames()->all());
    }

    public function test_concurrent_first_login_creates_one_user_and_one_identity(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for the real first-login race');
        }
        $path = $this->directory.'/race.sqlite';
        touch($path);
        config(['database.connections.race' => ['driver' => 'sqlite', 'database' => $path, 'foreign_key_constraints' => true, 'busy_timeout' => 5000, 'journal_mode' => 'WAL']]);
        DB::setDefaultConnection('race');
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('race');
                $deadline = microtime(true) + 5;
                while (! file_exists($this->directory.'/start') && microtime(true) < $deadline) {
                    usleep(1000);
                }
                try {
                    $user = $this->app->make(UserResolver::class)->resolve($this->identity());
                    $result = (string) $user->getAuthIdentifier();
                } catch (\Throwable $e) {
                    $result = 'error:'.$e->getMessage();
                }
                file_put_contents($this->directory.'/first-login-'.$i, $result);
                exit(0);
            }
            $children[] = $pid;
        }
        touch($this->directory.'/start');
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge('race');
        $first = file_get_contents($this->directory.'/first-login-0');
        $second = file_get_contents($this->directory.'/first-login-1');
        $this->assertSame('1', $first);
        $this->assertSame($first, $second);
        $this->assertSame(1, User::count());
        $this->assertSame(1, DB::table('cognito_identities')->count());
    }
}
