<?php

namespace Guestlist\LaravelCognito\Services;

use Guestlist\LaravelCognito\Data\LoginAttempt;
use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Illuminate\Http\Client\Factory;

final class AuthorizationClient
{
    public function __construct(private Settings $settings, private Factory $http) {}

    public function authorizationUrl(#[\SensitiveParameter] LoginAttempt $attempt, mixed $provider = null): string
    {
        $params = ['response_type' => 'code', 'client_id' => $this->settings->clientId(), 'redirect_uri' => $attempt->redirectUri, 'scope' => 'openid email profile', 'state' => $attempt->state, 'nonce' => $attempt->nonce, 'code_challenge' => $attempt->challenge(), 'code_challenge_method' => 'S256'];
        if ($provider !== null) {
            if (! is_string($provider) || ! in_array($provider, $this->settings->get('identity_providers', []), true)) {
                throw new CognitoException('invalid_identity_provider');
            }
            $params['identity_provider'] = $provider;
        }

        return $this->settings->domain().'/oauth2/authorize?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] LoginAttempt $attempt): string
    {
        if ($code === '' || strlen($code) > 4096 || preg_match('/[\x00-\x20\x7f]/', $code)) {
            throw new CognitoException('invalid_code');
        }
        $request = $this->http->asForm()->acceptJson()->connectTimeout($this->settings->integer('connect_timeout', 1, 10))->timeout($this->settings->integer('request_timeout', 1, 30))->withOptions(['allow_redirects' => false]);
        $secret = $this->settings->get('client_secret');
        if (is_string($secret) && $secret !== '') {
            $request = $request->withBasicAuth($this->settings->clientId(), $secret);
        }
        try {
            $response = $request->post($this->settings->domain().'/oauth2/token', ['grant_type' => 'authorization_code', 'client_id' => $this->settings->clientId(), 'redirect_uri' => $attempt->redirectUri, 'code' => $code, 'code_verifier' => $attempt->verifier]);
            $data = $response->json();
            if (! $response->successful() || ! is_array($data) || ! isset($data['id_token']) || ! is_string($data['id_token']) || $data['id_token'] === '' || strlen($data['id_token']) > 65536) {
                throw new CognitoException('token_exchange_failed');
            }

            return $data['id_token'];
        } catch (\Throwable) {
            throw new CognitoException('token_exchange_failed');
        }
    }

    public function logoutUrl(): string
    {
        return $this->settings->domain().'/logout?'.http_build_query(['client_id' => $this->settings->clientId(), 'logout_uri' => $this->settings->uri('logout_uri')], '', '&', PHP_QUERY_RFC3986);
    }
}
