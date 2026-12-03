<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Http\Client\Factory;
use RSL\LaravelCognito\Data\LoginAttempt;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class AuthorizationClient
{
    public function __construct(private Settings $settings, private Factory $http) {}

    public function authorizationUrl(#[\SensitiveParameter] LoginAttempt $attempt, bool $reauthenticate = false): string
    {
        $params = ['client_id' => $this->settings->clientId(), 'response_type' => 'code', 'scope' => 'openid email profile', 'redirect_uri' => $attempt->redirectUri, 'state' => $attempt->state];

        if ($attempt->verifier !== null) {
            $params['code_challenge'] = $attempt->challenge();
            $params['code_challenge_method'] = 'S256';
        }

        if ($attempt->nonce !== null) {
            $params['nonce'] = $attempt->nonce;
        }

        if ($reauthenticate) {
            $params['prompt'] = 'login';
            if ($this->settings->get('broker_compatibility') !== true) {
                $params['max_age'] = '0';
            }
        }

        return $this->settings->domain().'/login?'.http_build_query($params, '', '&', PHP_QUERY_RFC1738);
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
            $parameters = ['grant_type' => 'authorization_code', 'client_id' => $this->settings->clientId(), 'redirect_uri' => $attempt->redirectUri, 'code' => $code];
            if ($attempt->verifier !== null) {
                $parameters['code_verifier'] = $attempt->verifier;
            }
            $response = $request->post($this->settings->domain().'/oauth2/token', $parameters);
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
