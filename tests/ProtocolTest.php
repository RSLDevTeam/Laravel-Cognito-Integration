<?php

namespace Guestlist\LaravelCognito\Tests;

use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Guestlist\LaravelCognito\Services\AuthorizationClient;
use Guestlist\LaravelCognito\Services\LoginAttemptStore;
use Guestlist\LaravelCognito\Services\SafeRedirect;
use Guestlist\LaravelCognito\Services\Settings;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;

final class ProtocolTest extends TestCase
{
    public function test_pkce_authorization_encoding_and_provider_allowlist(): void
    {
        config(['cognito.identity_providers' => ['Example IdP']]);
        $session = $this->app['session']->driver();
        $attempt = $this->app->make(LoginAttemptStore::class)->create($session);
        $url = $this->app->make(AuthorizationClient::class)->authorizationUrl($attempt, 'Example IdP');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('https://test.auth.eu-west-2.amazoncognito.com/oauth2/authorize', strtok($url, '?'));
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame($attempt->challenge(), $query['code_challenge']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $attempt->verifier, true)), '+/', '-_'), '='), $query['code_challenge']);
        $this->assertSame('Example IdP', $query['identity_provider']);
        $this->expectException(CognitoException::class);
        $this->app->make(AuthorizationClient::class)->authorizationUrl($attempt, 'arbitrary');
    }

    #[DataProvider('secrets')]
    public function test_public_and_confidential_exchange(?string $secret): void
    {
        config(['cognito.client_secret' => $secret]);
        Http::fake(['*' => Http::response(['id_token' => 'id-token'])]);
        $attempt = $this->app->make(LoginAttemptStore::class)->create($this->app['session']->driver());
        $this->assertSame('id-token', $this->app->make(AuthorizationClient::class)->exchange('code+with=symbols', $attempt));
        Http::assertSent(function ($request) use ($attempt, $secret) {
            $this->assertSame($attempt->verifier, $request['code_verifier']);
            $this->assertSame(config('cognito.callback_uri'), $request['redirect_uri']);
            $this->assertArrayNotHasKey('client_secret', $request->data());
            $this->assertSame($secret ? ['Basic '.base64_encode('testclient:'.$secret)] : [], $request->header('Authorization'));

            return true;
        });
        Http::assertSentCount(1);
    }

    public static function secrets(): array
    {
        return [[null], [''], ['a-private-secret']];
    }

    #[DataProvider('failedExchanges')]
    public function test_failed_exchange_is_safe_and_not_retried(mixed $body, int $status): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $attempt = $this->app->make(LoginAttemptStore::class)->create($this->app['session']->driver());
        try {
            $this->app->make(AuthorizationClient::class)->exchange('sensitive-code', $attempt);
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('token_exchange_failed', $e->reason);
            $this->assertStringNotContainsString('sensitive-code', (string) $e);
        }
        Http::assertSentCount(1);
    }

    public static function failedExchanges(): array
    {
        return [[[], 200], ['invalid json', 200], [['id_token' => []], 200], [['id_token' => ''], 200], [['error' => 'sensitive'], 400], [['id_token' => 'token'], 302], [[], 500]];
    }

    public function test_transport_failure_is_safe(): void
    {
        Http::fake(fn () => throw new ConnectionException('sensitive remote text'));
        $attempt = $this->app->make(LoginAttemptStore::class)->create($this->app['session']->driver());
        $this->expectExceptionMessage('token_exchange_failed');
        $this->app->make(AuthorizationClient::class)->exchange('code', $attempt);
    }

    public function test_multiple_tabs_consumption_expiry_and_bound(): void
    {
        $store = $this->app->make(LoginAttemptStore::class);
        $session = $this->app['session']->driver();
        $first = $store->create($session);
        $second = $store->create($session);
        $this->assertSame($first->nonce, $store->consume($session, $first->state)->nonce);
        $this->assertSame($second->nonce, $store->consume($session, $second->state)->nonce);
        try {
            $store->consume($session, $first->state);
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('invalid_login_attempt', $e->reason);
        }
        for ($i = 0; $i < 8; $i++) {
            $store->create($session);
        } $this->assertCount(5, $session->get('cognito.attempts'));
        $this->app->make(ClockInterface::class)->timestamp += 301;
        $this->expectException(CognitoException::class);
        try {
            $store->consume($session, $first->state);
        } finally {
            $this->assertSame([], $session->get('cognito.attempts'));
        }
    }

    public function test_two_processes_can_consume_a_session_attempt_only_once(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is needed for the actual process race');
        }
        mkdir($this->directory.'/race-sessions', 0700, true);
        $session = new Store('race', new FileSessionHandler(new Filesystem, $this->directory.'/race-sessions', 120));
        $session->start();
        $attempt = $this->app->make(LoginAttemptStore::class)->create($session);
        $session->save();
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $lock = $this->app['cache']->store('file')->lock('race:'.$session->getId(), 120);
                $result = $lock->block(5, function () use ($session, $attempt) {
                    $copy = new Store('race', new FileSessionHandler(new Filesystem, $this->directory.'/race-sessions', 120), $session->getId());
                    $copy->start();
                    try {
                        $this->app->make(LoginAttemptStore::class)->consume($copy, $attempt->state);

                        return 'success';
                    } catch (CognitoException) {
                        return 'rejected';
                    }
                });
                file_put_contents($this->directory.'/result-'.$i, $result);
                exit(0);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        $results = [file_get_contents($this->directory.'/result-0'), file_get_contents($this->directory.'/result-1')];
        sort($results);
        $this->assertSame(['rejected', 'success'], $results);
    }

    #[DataProvider('redirects')]
    public function test_redirect_filter(mixed $input, string $expected): void
    {
        $this->assertSame($expected, (new SafeRedirect)->local($input, '/safe'));
    }

    public static function redirects(): array
    {
        return [['/account?tab=a', '/account?tab=a'], ['https://evil.test', '/safe'], ['//evil.test', '/safe'], ['/%2fevil.test', '/safe'], ['/%252fevil.test', '/safe'], ['/\\evil.test', '/safe'], ['/%5cevil', '/safe'], ["/\nLocation:evil", '/safe'], [[], '/safe'], ['javascript:alert(1)', '/safe'], ['/ok%0d%0aevil', '/safe']];
    }

    #[DataProvider('domains')]
    public function test_domain_injection_rejected(string $domain): void
    {
        config(['cognito.domain' => $domain]);
        $this->expectException(CognitoException::class);
        $this->app->make(Settings::class)->domain();
    }

    public static function domains(): array
    {
        return [['https://host.test'], ['a.test/path'], ['user@host.test'], ['host.test?x=y'], ['host.test#fragment'], ['host.test:443'], ['localhost'], ['-bad.test']];
    }

    public function test_partition_and_callback_validation(): void
    {
        config(['cognito.region' => 'cn-north-1', 'cognito.pool_id' => 'cn-north-1_POOL']);
        $this->assertSame('https://cognito-idp.cn-north-1.amazonaws.com.cn/cn-north-1_POOL', $this->app->make(Settings::class)->issuer());
        config(['cognito.callback_uri' => 'http://localhost:8000/cognito/callback', 'cognito.allow_local_http' => true]);
        $this->assertSame(config('cognito.callback_uri'), $this->app->make(Settings::class)->uri('callback_uri'));
        config(['cognito.callback_uri' => 'http://app.example.test/callback']);
        $this->expectException(CognitoException::class);
        $this->app->make(Settings::class)->uri('callback_uri');
    }

    public function test_code_redemption_uses_the_original_callback_from_the_consumed_attempt(): void
    {
        Http::fake(['*' => Http::response(['id_token' => 'test'])]);
        $store = $this->app->make(LoginAttemptStore::class);
        $session = $this->app['session']->driver();
        $attempt = $store->create($session);
        $original = $attempt->redirectUri;
        config(['cognito.callback_uri' => 'https://changed.example.test/callback']);
        $consumed = $store->consume($session, $attempt->state);
        $this->app->make(AuthorizationClient::class)->exchange('code', $consumed);
        Http::assertSent(fn ($request) => $request['redirect_uri'] === $original);
    }
}
