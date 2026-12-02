<?php

namespace RSL\LaravelCognito\Tests;

use Firebase\JWT\JWT;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\IdTokenVerifier;
use RSL\LaravelCognito\Services\LoginAttemptStore;

final class BrokerCompatibilityTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cognito.broker_compatibility', true);
    }

    private function begin(string $path = '/cognito/login'): array
    {
        $response = $this->get($path)->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringContainsString('/login?client_id=testclient&response_type=code&scope=openid+email+profile&redirect_uri=', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->withCookie(config('session.cookie'), session()->getId());

        return $query;
    }

    public function test_broker_login_omits_rejected_parameters_and_retains_state_and_s256_pkce(): void
    {
        $query = $this->begin('/cognito/login?nonce=injected&resource=injected&max_age=0');
        $this->assertSame(['client_id', 'response_type', 'scope', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method'], array_keys($query));
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['state']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge']);
        $this->assertNull(session('cognito.attempts')[0]['nonce']);
    }

    public function test_broker_reauthentication_uses_supported_prompt_without_max_age(): void
    {
        $query = $this->begin('/cognito/reauthenticate');
        $this->assertSame('login', $query['prompt']);
        foreach (['nonce', 'resource', 'max_age'] as $key) {
            $this->assertArrayNotHasKey($key, $query);
        }
        $this->assertSame('S256', $query['code_challenge_method']);
    }

    private function adapters(): void
    {
        $this->app->instance(UserResolver::class, new class implements UserResolver
        {
            public function resolve(VerifiedIdentity $identity): Authenticatable
            {
                $user = new User;
                $user->id = 42;

                return $user;
            }
        });
        $this->app->instance(AccessPolicy::class, new class implements AccessPolicy
        {
            public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
            {
                return true;
            }
        });
    }

    private function token(): string
    {
        $claims = $this->claims();
        unset($claims['nonce']);

        return JWT::encode($claims, Keys::private(), 'RS256', 'test-key');
    }

    public function test_nonce_free_signed_broker_callback_validates_state_and_sends_pkce_verifier(): void
    {
        $this->adapters();
        $query = $this->begin();
        $verifier = session('cognito.attempts')[0]['verifier'];
        Http::fake(['https://test.auth.*' => Http::response(['id_token' => $this->token()]), 'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]])]);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'broker-code', 'state' => $query['state']]))->assertRedirect('/');
        $this->assertAuthenticated();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/oauth2/token') && $request['code_verifier'] === $verifier);
        // A token without auth_time cannot authorize sensitive password actions.
        $this->assertFalse(session()->has('cognito.recent_at'));
        $this->get('/cognito/callback?'.http_build_query(['code' => 'broker-code', 'state' => $query['state']]))->assertForbidden();
        Http::assertSentCount(2);
    }

    public function test_broker_callback_still_rejects_wrong_state_before_token_exchange(): void
    {
        $this->begin();
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => str_repeat('x', 43)]))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_nonce_requirement_is_bound_to_attempt_even_after_configuration_changes(): void
    {
        config(['cognito.broker_compatibility' => false]);
        $query = $this->begin();
        $this->assertArrayHasKey('nonce', $query);
        config(['cognito.broker_compatibility' => true]);
        $this->adapters();
        Http::fake(['https://test.auth.*' => Http::response(['id_token' => $this->token()]), 'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]])]);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]))->assertForbidden();
        $this->assertGuest();
    }

    public function test_direct_cognito_mode_still_sends_and_validates_nonce(): void
    {
        config(['cognito.broker_compatibility' => false]);
        $query = $this->begin('/cognito/reauthenticate');
        $this->assertArrayHasKey('nonce', $query);
        $this->assertSame('0', $query['max_age']);
        $this->fakeKeys();
        $this->expectExceptionMessage('invalid_id_token');
        $this->app->make(IdTokenVerifier::class)->verify($this->token(), $query['nonce']);
    }

    public function test_broker_attempt_stays_nonce_free_after_configuration_changes(): void
    {
        $store = $this->app->make(LoginAttemptStore::class);
        $session = $this->app['session']->driver();
        $attempt = $store->create($session);
        config(['cognito.broker_compatibility' => false]);
        $this->assertNull($store->consume($session, $attempt->state)->nonce);
    }
}
