<?php

namespace Guestlist\LaravelCognito\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Client\Factory;

final class JwksProvider
{
    public function __construct(private Settings $settings, private CacheFactory $cache, private Factory $http) {}

    public function key(string $kid): Key
    {
        if ($kid === '' || strlen($kid) > 256) {
            throw new CognitoException('invalid_signing_key');
        }
        $cache = $this->cache->store($this->settings->get('cache_store'));
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new CognitoException('lock_capable_cache_required');
        }
        $base = $this->settings->get('cache_prefix').hash('sha256', $this->settings->issuer());
        try {
            $keys = $cache->get($base);
            if (is_array($keys) && isset($keys[$kid])) {
                return JWK::parseKey($keys[$kid], 'RS256');
            }

            return $store->lock($base.':lock', 35)->block(5, function () use ($cache, $base, $kid) {
                $keys = $cache->get($base);
                if (is_array($keys) && isset($keys[$kid])) {
                    return JWK::parseKey($keys[$kid], 'RS256');
                }
                if ($cache->has($base.':cooldown')) {
                    throw new CognitoException('unknown_signing_key');
                }
                $cache->put($base.':cooldown', true, $this->settings->integer('jwks_refresh_interval', 10, 300));
                $response = $this->http->acceptJson()->connectTimeout($this->settings->integer('connect_timeout', 1, 10))->timeout($this->settings->integer('request_timeout', 1, 30))->withOptions(['allow_redirects' => false])->get($this->settings->issuer().'/.well-known/jwks.json');
                $body = $response->json();
                if (! $response->successful() || strlen($response->body()) > 262144 || ! is_array($body) || ! isset($body['keys']) || ! is_array($body['keys']) || count($body['keys']) > 20) {
                    throw new CognitoException('jwks_unavailable');
                }
                $keys = [];
                foreach ($body['keys'] as $key) {
                    if (! is_array($key) || ($key['kty'] ?? null) !== 'RSA' || ($key['use'] ?? null) !== 'sig' || ($key['alg'] ?? null) !== 'RS256' || ! is_string($key['kid'] ?? null) || ! is_string($key['n'] ?? null) || ! is_string($key['e'] ?? null) || isset($key['d']) || (isset($key['key_ops']) && (! is_array($key['key_ops']) || ! in_array('verify', $key['key_ops'], true)))) {
                        continue;
                    }
                    if (isset($keys[$key['kid']])) {
                        throw new CognitoException('invalid_jwks');
                    }
                    JWK::parseKey($key, 'RS256');
                    $keys[$key['kid']] = $key;
                }
                if ($keys === []) {
                    throw new CognitoException('invalid_jwks');
                }
                $cache->put($base, $keys, $this->settings->integer('jwks_ttl', 60, 86400));
                if (! isset($keys[$kid])) {
                    throw new CognitoException('unknown_signing_key');
                }

                return JWK::parseKey($keys[$kid], 'RS256');
            });
        } catch (CognitoException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new CognitoException('jwks_unavailable');
        }
    }
}
