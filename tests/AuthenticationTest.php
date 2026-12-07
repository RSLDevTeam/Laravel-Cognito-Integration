<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RSL\LaravelCognito\Auth\EloquentAccessPolicy;
use RSL\LaravelCognito\Auth\EloquentUserResolver;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\CognitoAdminService;

final class AuthenticationTest extends TestCase
{
    private function begin(): array
    {
        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->withCookie(config('session.cookie'), $this->app['session']->driver()->getId());

        return $params;
    }

    public function test_browser_query_cannot_override_login_security_or_client_parameters(): void
    {
        $response = $this->get('/cognito/login?'.http_build_query(['state' => 'injected', 'nonce' => 'injected', 'scope' => 'admin', 'client_id' => 'other', 'redirect_uri' => 'https://evil.test', 'code_challenge' => 'injected', 'identity_provider' => 'evil', 'max_age' => 1]));
        $response->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringContainsString('/login?client_id=testclient&response_type=code&scope=openid+email+profile&redirect_uri=', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(config('cognito.callback_uri'), $query['redirect_uri']);
        $this->assertNotSame('injected', $query['state']);
        $this->assertNotSame('injected', $query['nonce']);
        $this->assertNotSame('injected', $query['code_challenge']);
        $this->assertArrayNotHasKey('identity_provider', $query);
        $this->assertArrayNotHasKey('max_age', $query);
    }

    private function adapters(bool $allow = true): array
    {
        $user = new User;
        $user->id = 42;
        $resolver = new class($user) implements UserResolver
        {
            public int $calls = 0;

            public function __construct(private Authenticatable $user) {}

            public function resolve(VerifiedIdentity $identity): Authenticatable
            {
                $this->calls++;

                return $this->user;
            }
        };
        $policy = new class($allow) implements AccessPolicy
        {
            public int $calls = 0;

            public function __construct(private bool $allowed) {}

            public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
            {
                $this->calls++;

                return $this->allowed;
            }
        };
        $this->app->instance(UserResolver::class, $resolver);
        $this->app->instance(AccessPolicy::class, $policy);

        return [$resolver, $policy];
    }

    private function tokenResponse(string $nonce, array $claims = []): void
    {
        Http::fake([
            'https://test.auth.*' => Http::response(['id_token' => $this->signed(array_replace(['nonce' => $nonce], $claims))]),
            'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]]),
        ]);
    }

    public function test_full_signed_login_regenerates_session_uses_guard_and_no_iam(): void
    {
        config(['auth.guards.application' => ['driver' => 'session', 'provider' => 'users'], 'cognito.guard' => 'application']);
        [$resolver,$policy] = $this->adapters();
        $params = $this->begin();
        $session = $this->app['session']->driver();
        $old = $session->getId();
        $session->put('url.intended', '/account');
        $session->save();
        $this->tokenResponse($params['nonce']);
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'valid-code']))->assertRedirect('/account');
        $this->assertAuthenticated('application');
        $this->assertGuest('web');
        $this->assertNotSame($old, $session->getId());
        $this->assertSame(1, $resolver->calls);
        $this->assertSame(1, $policy->calls);
        $this->assertSame([], $session->get('cognito.attempts'));
        $this->assertStringNotContainsString('id_token', serialize($session->all()));
        $this->assertFalse($this->app->resolved(CognitoAdminService::class));
        // Replay using the original session cookie cannot redeem or authenticate a second time.
        $this->app['auth']->forgetGuards();
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'valid-code']))->assertForbidden();
        $this->assertSame(1, $resolver->calls);
        Http::assertSentCount(2);
    }

    #[DataProvider('badCallbacks')]
    public function test_invalid_callback_never_reaches_http_or_adapters(array $query): void
    {
        [$resolver,$policy] = $this->adapters();
        $this->begin();
        $this->get('/cognito/callback?'.http_build_query($query))->assertForbidden()->assertDontSee('sensitive');
        $this->assertSame(0, $resolver->calls);
        $this->assertSame(0, $policy->calls);
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public static function badCallbacks(): array
    {
        return [[[]], [['state' => 'wrong', 'code' => 'sensitive']], [['state' => ['bad'], 'code' => 'sensitive']]];
    }

    public function test_denial_consumes_attempt_before_handling_provider_error(): void
    {
        [$resolver] = $this->adapters();
        $params = $this->begin();
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'error' => 'denied', 'error_description' => 'sensitive']))->assertForbidden()->assertDontSee('sensitive');
        $this->assertSame([], $this->app['session']->get('cognito.attempts'));
        $this->assertSame(0, $resolver->calls);
        Http::assertNothingSent();
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'code']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_missing_or_array_code_consumes_attempt(): void
    {
        $params = $this->begin();
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => ['bad']]))->assertForbidden();
        $this->assertSame([], $this->app['session']->get('cognito.attempts'));
        Http::assertNothingSent();
    }

    public function test_bad_signature_prevents_resolution_and_policy(): void
    {
        [$resolver,$policy] = $this->adapters();
        $params = $this->begin();
        $this->tokenResponse('wrong-nonce');
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'code']))->assertForbidden();
        $this->assertSame(0, $resolver->calls);
        $this->assertSame(0, $policy->calls);
        $this->assertGuest();
    }

    public function test_policy_denial_happens_before_login(): void
    {
        [$resolver,$policy] = $this->adapters(false);
        $params = $this->begin();
        $this->tokenResponse($params['nonce']);
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'code']))->assertForbidden();
        $this->assertSame(1, $resolver->calls);
        $this->assertSame(1, $policy->calls);
        $this->assertGuest();
    }

    public function test_blocked_role_is_rejected_before_any_custom_user_resolution(): void
    {
        config(['cognito.blocked_roles' => ['Blocked']]);
        [$resolver, $policy] = $this->adapters();
        $params = $this->begin();
        $this->tokenResponse($params['nonce'], ['custom:user_role' => 'member, Blocked ']);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $params['state']]))->assertForbidden();
        $this->assertSame(0, $resolver->calls);
        $this->assertSame(0, $policy->calls);
        $this->assertGuest();
    }

    public function test_external_intended_url_is_discarded(): void
    {
        $this->adapters();
        $params = $this->begin();
        $session = $this->app['session']->driver();
        $session->put('url.intended', '//evil.test');
        $session->save();
        $this->tokenResponse($params['nonce']);
        $this->get('/cognito/callback?'.http_build_query(['state' => $params['state'], 'code' => 'code']))->assertRedirect('/');
    }

    public function test_post_logout_invalidates_session_and_cognito_url_is_encoded(): void
    {
        $this->begin();
        $session = $this->app['session']->driver();
        $oldId = $session->getId();
        $oldToken = $session->token();
        $session->put('private', 'value');
        $session->save();
        $response = $this->post('/cognito/logout')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame(config('cognito.logout_uri'), $params['logout_uri']);
        $this->assertSame('testclient', $params['client_id']);
        $this->assertFalse($session->has('private'));
        $this->assertNotSame($oldId, $session->getId());
        $this->assertNotSame($oldToken, $session->token());
        $this->get('/cognito/logout')->assertStatus(405);
        $this->get('/cognito/signed-out')->assertOk()->assertSee('Signed out');
    }

    public function test_logout_still_completes_when_remote_configuration_fails(): void
    {
        $this->begin();
        config(['cognito.domain' => 'bad/host']);
        $this->post('/cognito/logout')->assertOk()->assertSee('Your session in '.config('app.name').' has ended');
        $this->assertGuest();
    }

    public function test_csrf_rejects_post_logout_without_token(): void
    {
        $this->begin();
        // Laravel skips CSRF in testing; enable its real non-test behavior for this assertion.
        $this->app['env'] = 'production';
        $this->post('/cognito/logout')->assertStatus(419);
    }

    public function test_routes_middleware_publish_assets_and_required_bindings(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('cognito.callback');
        $this->assertContains('web', $route->middleware());
        $this->assertSame(120, $route->locksFor());
        foreach (['cognito-config', 'cognito-views', 'cognito-migrations'] as $tag) {
            $this->assertNotEmpty(ServiceProvider::pathsToPublish(null, $tag));
        }
        $this->assertInstanceOf(EloquentUserResolver::class, $this->app->make(UserResolver::class));
        $this->assertInstanceOf(EloquentAccessPolicy::class, $this->app->make(AccessPolicy::class));
    }

    public function test_optional_migration_and_password_routes_are_disabled_by_default(): void
    {
        $this->get('/cognito/password')->assertNotFound();
        $this->postJson('/api/cognito-migrate/v1/verify', [])->assertNotFound();
        $this->assertFalse(config('cognito.sync.registration'));
        $this->assertFalse(config('cognito.sync.profile'));
        $this->assertFalse(config('cognito.sync.roles'));
    }

    public function test_browser_session_driver_is_rejected(): void
    {
        config(['session.driver' => 'cookie']);
        $this->get('/cognito/login')->assertForbidden();
        Http::assertNothingSent();
    }
}
