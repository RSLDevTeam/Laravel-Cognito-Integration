<?php

namespace RSL\LaravelCognito\Services;

use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class IdTokenVerifier
{
    public function __construct(private Settings $settings, private JwksProvider $jwks, private ClockInterface $clock) {}

    public function verify(#[\SensitiveParameter] string $token, #[\SensitiveParameter] ?string $nonce): VerifiedIdentity
    {
        $changedClock = false;
        $oldTime = null;
        $oldSkew = 0;
        try {
            if (strlen($token) > 65536 || ! preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token)) {
                throw new \UnexpectedValueException;
            }
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null) || isset($header['crit'])) {
                throw new \UnexpectedValueException;
            }
            $key = $this->jwks->key($header['kid']);
            // Finish all potentially yielding I/O before changing the library clock.
            $oldTime = JWT::$timestamp;
            $oldSkew = JWT::$leeway;
            $changedClock = true;
            JWT::$timestamp = $now = $this->clock->now()->getTimestamp();
            JWT::$leeway = $skew = $this->settings->integer('clock_skew', 0, 120);
            $claims = (array) JWT::decode($token, $key);
            foreach (['iss', 'sub', 'token_use'] as $key) {
                if (! isset($claims[$key]) || ! is_string($claims[$key]) || $claims[$key] === '') {
                    throw new \UnexpectedValueException;
                }
            }
            // The expected nonce is captured at login start, never inferred from the token.
            if ($nonce !== null && (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce']))) {
                throw new \UnexpectedValueException;
            }
            if (array_key_exists('nonce', $claims) && ! is_string($claims['nonce'])) {
                throw new \UnexpectedValueException;
            }
            foreach (['exp', 'iat'] as $key) {
                if (! isset($claims[$key]) || ! is_int($claims[$key]) || $claims[$key] <= 0) {
                    throw new \UnexpectedValueException;
                }
            }
            if (array_key_exists('nbf', $claims) && ! is_int($claims['nbf'])) {
                throw new \UnexpectedValueException;
            }
            if ($claims['iss'] !== $this->settings->issuer() || $claims['token_use'] !== 'id' || $claims['exp'] <= $now - $skew || $claims['iat'] > $now + $skew || $claims['exp'] <= $claims['iat'] || (isset($claims['nbf']) && $claims['nbf'] > $now + $skew)) {
                throw new \UnexpectedValueException;
            }
            $aud = $claims['aud'] ?? null;
            $client = $this->settings->clientId();
            if (is_array($aud)) {
                if ($aud === [] || array_filter($aud, fn ($v) => ! is_string($v) || $v === '') || ! in_array($client, $aud, true) || (count($aud) > 1 && ($claims['azp'] ?? null) !== $client)) {
                    throw new \UnexpectedValueException;
                }
            } elseif (! is_string($aud) || $aud !== $client) {
                throw new \UnexpectedValueException;
            }
            if (array_key_exists('azp', $claims) && $claims['azp'] !== $client) {
                throw new \UnexpectedValueException;
            }
            foreach (['email', 'cognito:username', 'name', 'given_name', 'family_name', 'preferred_username', 'picture', 'locale'] as $key) {
                if (array_key_exists($key, $claims) && ! is_string($claims[$key])) {
                    throw new \UnexpectedValueException;
                }
            }
            if (array_key_exists('email_verified', $claims) && ! is_bool($claims['email_verified'])) {
                throw new \UnexpectedValueException;
            }

            // Normalize nested claims to immutable-by-copy arrays, never expose mutable stdClass values.
            return new VerifiedIdentity(json_decode(json_encode($claims, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            throw new CognitoException('invalid_id_token');
        } finally {
            if ($changedClock) {
                JWT::$timestamp = $oldTime;
                JWT::$leeway = $oldSkew;
            }
        }
    }
}
