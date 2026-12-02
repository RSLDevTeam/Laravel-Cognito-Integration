<?php

namespace Guestlist\LaravelCognito\Tests;

use Firebase\JWT\JWT;
use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Guestlist\LaravelCognito\Services\IdTokenVerifier;
use Guestlist\LaravelCognito\Services\JwksProvider;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class VerifierTest extends TestCase
{
    public function test_real_signature_and_immutable_claims_without_token_material(): void
    {
        $this->fakeKeys();
        $identity = $this->app->make(IdTokenVerifier::class)->verify($this->signed(['email_verified' => false, 'custom:data' => ['a' => 1]]), 'expected-nonce');
        $this->assertSame('remote-user', $identity->username);
        $this->assertFalse($identity->emailVerified);
        $this->assertTrue($identity->hasClaim('email_verified'));
        $this->assertFalse($identity->hasClaim('nonce'));
        $copy = $identity->claim('custom:data');
        $copy['a'] = 2;
        $this->assertSame(['a' => 1], $identity->claim('custom:data'));
        $this->assertStringNotContainsString('expected-nonce', json_encode($identity));
        Http::assertSentCount(1);
    }

    #[DataProvider('badClaims')]
    public function test_invalid_claims_are_rejected(array $overrides): void
    {
        $this->fakeKeys();
        $this->expectException(CognitoException::class);
        $this->expectExceptionMessage('invalid_id_token');
        $this->app->make(IdTokenVerifier::class)->verify($this->signed($overrides), 'expected-nonce');
    }

    public static function badClaims(): array
    {
        return array_map(fn ($v) => [$v], [
            ['iss' => 'https://evil.test'], ['aud' => 'other'], ['aud' => ['other']], ['aud' => ['testclient', 'other']],
            ['aud' => ['testclient', 1], 'azp' => 'testclient'], ['azp' => 'other'], ['token_use' => 'access'], ['sub' => ''], ['sub' => null], ['sub' => 123],
            ['exp' => null], ['exp' => '1900000300'], ['exp' => 1900000000.5], ['exp' => 1899999900], ['iat' => 1900000100],
            ['iat' => null], ['iat' => '1900000000'], ['iat' => -1], ['exp' => 1899999999, 'iat' => 1899999999],
            ['nonce' => 'other'], ['nonce' => []], ['email_verified' => 'true'], ['email_verified' => null], ['email' => []], ['name' => false],
            ['nbf' => 1900000100], ['nbf' => '1900000000'], ['nbf' => null], ['nbf' => 1900000000, 'iat' => 1900000100],
        ]);
    }

    #[DataProvider('missingClaims')]
    public function test_required_claims_cannot_be_missing(string $missing): void
    {
        $this->fakeKeys();
        $claims = $this->claims();
        unset($claims[$missing]);
        $token = JWT::encode($claims, Keys::private(), 'RS256', 'test-key');
        $this->expectException(CognitoException::class);
        $this->app->make(IdTokenVerifier::class)->verify($token, 'expected-nonce');
    }

    public static function missingClaims(): array
    {
        return array_map(fn ($v) => [$v], ['iss', 'aud', 'sub', 'exp', 'iat', 'nonce', 'token_use']);
    }

    public function test_optional_email_and_authorized_party(): void
    {
        $this->fakeKeys();
        $claims = $this->claims();
        unset($claims['email'],$claims['email_verified']);
        $claims['aud'] = ['testclient', 'another'];
        $claims['azp'] = 'testclient';
        $token = JWT::encode($claims, Keys::private(), 'RS256', 'test-key');
        $identity = $this->app->make(IdTokenVerifier::class)->verify($token, 'expected-nonce');
        $this->assertNull($identity->email);
        $this->assertNull($identity->emailVerified);
        $this->assertFalse($identity->hasClaim('email_verified'));
    }

    #[DataProvider('malformedTokens')]
    public function test_malformed_or_algorithm_confusion_tokens(string $token): void
    {
        $this->fakeKeys();
        $this->expectException(CognitoException::class);
        $this->app->make(IdTokenVerifier::class)->verify($token, 'expected-nonce');
    }

    public static function malformedTokens(): array
    {
        return [[''], ['e30.e30.'], ['abc'], ['a.b.c.d'], ['@@@.abc.abc'], ['eyJhbGciOiJub25lIn0.e30.eA'], [JWT::encode(['sub' => 'bad'], str_repeat('x', 32), 'HS256', 'test-key')]];
    }

    public function test_invalid_signature_and_exception_does_not_contain_token(): void
    {
        $this->fakeKeys();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $token = $this->signed(private: $private);
        try {
            $this->app->make(IdTokenVerifier::class)->verify($token, 'expected-nonce');
            $this->fail('Invalid signature accepted');
        } catch (CognitoException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($token, (string) $e);
        }
    }

    public function test_known_keys_cached_and_unknown_key_refresh_is_throttled_then_rotates(): void
    {
        Http::fake(['*' => Http::sequence()->push(['keys' => [Keys::jwk()]])->push(['keys' => [Keys::jwk('rotated')]])]);
        $keys = $this->app->make(JwksProvider::class);
        $keys->key('test-key');
        $keys->key('test-key');
        for ($i = 0; $i < 3; $i++) {
            try {
                $keys->key('random-'.$i);
                $this->fail();
            } catch (CognitoException $e) {
                $this->assertSame('unknown_signing_key', $e->reason);
            }
        }
        Http::assertSentCount(1);
        // Advance Laravel's cache clock past the refresh cooldown, independently of token clock.
        $this->travel(31)->seconds();
        // The second response contains the rotated key.
        $this->assertSame('RS256', $keys->key('rotated')->getAlgorithm());
        Http::assertSentCount(2);
    }

    public function test_jwks_isolation_and_fail_closed_fetch(): void
    {
        Http::fake(['*' => Http::sequence()->push(['keys' => [Keys::jwk()]])->push(['keys' => [Keys::jwk()]])->push('failure', 503)]);
        $keys = $this->app->make(JwksProvider::class);
        $keys->key('test-key');
        config(['cognito.pool_id' => 'eu-west-2_OTHER']);
        $keys->key('test-key');
        Http::assertSentCount(2);
        config(['cognito.pool_id' => 'eu-west-2_THIRD']);
        // Third fetch is a transport-level service failure.
        $this->expectException(CognitoException::class);
        $keys->key('test-key');
    }

    #[DataProvider('badJwks')]
    public function test_invalid_jwks_is_rejected(array $body): void
    {
        Http::fake(['*' => Http::response($body)]);
        $this->expectException(CognitoException::class);
        $this->app->make(JwksProvider::class)->key('test-key');
    }

    public static function badJwks(): array
    {
        return [[[]], [['keys' => []]], [['keys' => [['kty' => 'oct', 'kid' => 'test-key']]]], [['keys' => [['kty' => 'RSA', 'kid' => 'test-key', 'alg' => 'HS256', 'use' => 'sig']]]]];
    }

    public function test_clock_globals_restored_even_when_verification_fails(): void
    {
        $old = JWT::$timestamp;
        try {
            $this->app->make(IdTokenVerifier::class)->verify('bad', 'nonce');
        } catch (CognitoException) {
        }
        $this->assertSame($old, JWT::$timestamp);
    }

    public function test_token_headers_cannot_redirect_key_fetches(): void
    {
        $this->fakeKeys();
        $token = JWT::encode($this->claims(), Keys::private(), 'RS256', 'test-key', ['jku' => 'https://evil.test/keys', 'x5u' => 'https://evil.test/cert']);
        $this->app->make(IdTokenVerifier::class)->verify($token, 'expected-nonce');
        Http::assertSent(fn ($request) => $request->url() === $this->claims()['iss'].'/.well-known/jwks.json');
        Http::assertSentCount(1);
    }

    public function test_expired_cached_keys_are_not_used_during_an_outage(): void
    {
        Http::fake(['*' => Http::sequence()->push(['keys' => [Keys::jwk()]])->push('unavailable', 503)]);
        $keys = $this->app->make(JwksProvider::class);
        $keys->key('test-key');
        $this->travel(3601)->seconds();
        $this->expectExceptionMessage('jwks_unavailable');
        try {
            $keys->key('test-key');
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_duplicate_key_ids_fail_closed(): void
    {
        $this->fakeKeys([Keys::jwk(), Keys::jwk()]);
        $this->expectExceptionMessage('invalid_jwks');
        $this->app->make(JwksProvider::class)->key('test-key');
    }
}
