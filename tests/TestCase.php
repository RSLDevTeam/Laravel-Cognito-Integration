<?php

namespace RSL\LaravelCognito\Tests;

use Firebase\JWT\JWT;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\CognitoServiceProvider;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected string $directory;

    protected function getPackageProviders($app): array
    {
        return [CognitoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/cognito-tests-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        mkdir($this->directory.'/sessions', 0700, true);
        $app['config']->set([
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'cognito.broker_compatibility' => false, // Existing strict OIDC tests remain enabled.
            'cognito.region' => 'eu-west-2', 'cognito.pool_id' => 'eu-west-2_TEST',
            'cognito.domain' => 'test.auth.eu-west-2.amazoncognito.com', 'cognito.client_id' => 'testclient',
            'cognito.callback_uri' => 'https://app.example.test/cognito/callback',
            'cognito.logout_uri' => 'https://app.example.test/cognito/signed-out',
            'cognito.cache_store' => 'file', 'cache.default' => 'file',
            'cache.stores.file' => ['driver' => 'file', 'path' => $this->directory.'/cache', 'lock_path' => $this->directory.'/locks'],
            'session.driver' => 'file', 'session.files' => $this->directory.'/sessions', 'session.block_store' => 'file',
            'database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(ClockInterface::class, new FrozenClock);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem)->deleteDirectory($this->directory);
    }

    protected function signed(array $overrides = [], ?string $kid = 'test-key', string $algorithm = 'RS256', ?string $private = null): string
    {
        return JWT::encode(array_replace($this->claims(), $overrides), $private ?? Keys::private(), $algorithm, $kid);
    }

    protected function claims(): array
    {
        return ['iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST', 'sub' => '11111111-1111-1111-1111-111111111111', 'aud' => 'testclient', 'token_use' => 'id', 'iat' => 1900000000, 'exp' => 1900000300, 'nonce' => 'expected-nonce', 'email' => 'user@example.test', 'email_verified' => true, 'cognito:username' => 'remote-user'];
    }

    protected function fakeKeys(array $keys = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://cognito-idp.*' => Http::response(['keys' => $keys ?: [Keys::jwk()]], 200)]);
    }
}
