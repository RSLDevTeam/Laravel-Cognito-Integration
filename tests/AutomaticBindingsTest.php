<?php

namespace RSL\LaravelCognito\Tests;

use Firebase\JWT\JWT;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RSL\LaravelCognito\Auth\EloquentAccessPolicy;
use RSL\LaravelCognito\Auth\EloquentUserResolver;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\LocalUsers;

final class AutomaticBindingsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set(['auth.providers.users.model' => FeatureUser::class, 'cognito.broker_compatibility' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        // Discover the package migration through the host's normal migration command.
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    private function identity(array $values = []): VerifiedIdentity
    {
        return new VerifiedIdentity(array_replace($this->claims(), $values));
    }

    public function test_default_bindings_infer_the_host_model_without_provider_changes(): void
    {
        $this->assertNull(config('cognito.provisioning.model'));
        $this->assertInstanceOf(EloquentUserResolver::class, app(UserResolver::class));
        $this->assertInstanceOf(EloquentAccessPolicy::class, app(AccessPolicy::class));
        $this->assertSame(FeatureUser::class, app(LocalUsers::class)->modelClass());
        $this->assertSame(1, DB::table('migrations')->where('migration', '2026_12_01_000001_create_cognito_identities')->count());
    }

    private function signedCallbackUrl(): string
    {
        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->withCookie(config('session.cookie'), session()->getId());
        $claims = $this->claims();
        unset($claims['nonce']);
        Http::fake([
            'https://test.auth.*' => Http::response(['id_token' => JWT::encode($claims, Keys::private(), 'RS256', 'test-key')]),
            'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]]),
        ]);

        return '/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]);
    }

    public function test_signed_callback_cannot_create_an_unlinked_user_by_default(): void
    {
        $this->assertFalse(config('cognito.provisioning.create_users'));
        $this->get($this->signedCallbackUrl())->assertForbidden();
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('cognito_identities', 0);
    }

    public function test_signed_callback_authenticates_a_prelinked_user_without_automatic_creation(): void
    {
        $user = FeatureUser::create(['name' => 'Local', 'email' => 'user@example.test', 'password' => 'local-password']);
        app(LocalUsers::class)->link($user, $this->identity()->subject);

        $this->get($this->signedCallbackUrl())->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('cognito_identities', 1);
    }

    public function test_full_broker_callback_provisions_and_logs_in_when_creation_is_enabled(): void
    {
        config(['cognito.provisioning.create_users' => true]);

        $this->get($this->signedCallbackUrl())->assertRedirect('/');
        $this->assertAuthenticated();
        $user = FeatureUser::sole();
        $this->assertSame('remote-user', $user->name); // Cognito name is optional.
        $this->assertSame('user@example.test', $user->email);
        $this->assertSame($user->id, DB::table('cognito_identities')->sole()->user_id);
    }

    #[DataProvider('unavailableAccounts')]
    public function test_disabled_and_deleted_users_are_denied_before_profile_updates(string $state): void
    {
        $resolver = app(UserResolver::class);
        $user = FeatureUser::create(['name' => 'Local', 'email' => 'user@example.test', 'password' => 'local-password']);
        app(LocalUsers::class)->link($user, $this->identity()->subject);
        if ($state === 'disabled') {
            $user->update(['disabled' => true]);
        } else {
            $user->delete();
        }
        $this->assertFalse(app(AccessPolicy::class)->allows($user, $this->identity()));
        $this->expectExceptionMessage('local_account_disabled');
        try {
            $resolver->resolve($this->identity(['email' => 'changed@example.test']));
        } finally {
            $this->assertSame('user@example.test', DB::table('users')->where('id', $user->id)->value('email'));
        }
    }

    public static function unavailableAccounts(): array
    {
        return [['disabled'], ['deleted']];
    }

    public function test_default_policy_rejects_unsaved_and_unrelated_user_models(): void
    {
        $policy = app(AccessPolicy::class);
        $this->assertFalse($policy->allows(new FeatureUser, $this->identity()));
        $unrelated = new User;
        $unrelated->id = 1;
        $unrelated->exists = true;
        $this->assertFalse($policy->allows($unrelated, $this->identity()));
    }

    public function test_configured_guard_selects_its_own_user_provider_and_explicit_model_overrides_it(): void
    {
        config([
            'cognito.guard' => 'other',
            'cognito.provisioning.create_users' => true,
            'auth.guards.other' => ['driver' => 'session', 'provider' => 'members'],
            'auth.providers.members' => ['driver' => 'eloquent', 'model' => \Example\Models\User::class],
        ]);
        $user = app(UserResolver::class)->resolve($this->identity());
        $this->assertInstanceOf(\Example\Models\User::class, $user);
        $this->assertTrue(app(AccessPolicy::class)->allows($user, $this->identity()));
        config(['cognito.provisioning.model' => FeatureUser::class]);
        $this->assertSame(FeatureUser::class, app(LocalUsers::class)->modelClass());
    }

    public function test_non_eloquent_providers_fail_without_guessing_a_different_model(): void
    {
        config(['auth.providers.users.driver' => 'database']);
        $this->expectExceptionMessage('eloquent_user_model_required');
        app(LocalUsers::class)->model();
    }

    public function test_existing_custom_resolver_and_policy_bindings_are_never_replaced(): void
    {
        $user = new User;
        $resolver = new class($user) implements UserResolver
        {
            public function __construct(private Authenticatable $user) {}

            public function resolve(VerifiedIdentity $identity): Authenticatable
            {
                return $this->user;
            }
        };
        $policy = new class implements AccessPolicy
        {
            public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
            {
                return false;
            }
        };
        $this->app->instance(UserResolver::class, $resolver);
        $this->app->instance(AccessPolicy::class, $policy);
        (new CognitoServiceProvider($this->app))->register();
        $this->assertSame($resolver, app(UserResolver::class));
        $this->assertSame($policy, app(AccessPolicy::class));
    }

    public function test_invalid_explicit_resolver_does_not_fall_back_to_default(): void
    {
        config(['cognito.user_resolver' => \stdClass::class]);
        $this->expectExceptionMessage('missing_binding_user_resolver');
        app(UserResolver::class);
    }

    public function test_administration_still_requires_explicit_host_authorization(): void
    {
        $this->expectExceptionMessage('missing_binding_admin.authorization');
        app(AdminAuthorization::class);
    }
}
