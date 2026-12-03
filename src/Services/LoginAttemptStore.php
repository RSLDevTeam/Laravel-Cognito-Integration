<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Data\LoginAttempt;
use RSL\LaravelCognito\Exceptions\CognitoException;

/** All callers must hold the Laravel session lock across read, mutation and save. */
final class LoginAttemptStore
{
    public function __construct(private Settings $settings, private ClockInterface $clock) {}

    public function create(#[\SensitiveParameter] Session $session): LoginAttempt
    {
        $attempts = $this->clean($session);
        while (count($attempts) >= $this->settings->integer('attempt_limit', 1, 20)) {
            array_shift($attempts);
        }
        $random = fn () => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $broker = $this->settings->get('broker_compatibility') === true;
        $attempt = new LoginAttempt($random(), $broker ? null : $random(), $broker ? null : $random(), $this->clock->now()->getTimestamp() + $this->settings->integer('attempt_lifetime', 60, 900), $this->settings->uri('callback_uri'));
        $attempts[] = ['state' => $attempt->state, 'nonce' => $attempt->nonce, 'verifier' => $attempt->verifier, 'expires' => $attempt->expiresAt, 'redirect_uri' => $attempt->redirectUri];
        $session->put('cognito.attempts', $attempts);

        return $attempt;
    }

    public function consume(#[\SensitiveParameter] Session $session, mixed $state): LoginAttempt
    {
        $attempts = $this->clean($session);
        if (! is_string($state) || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $state)) {
            throw new CognitoException('invalid_login_attempt');
        }
        foreach ($attempts as $index => $entry) {
            if (hash_equals($entry['state'], $state)) {
                unset($attempts[$index]);
                $session->put('cognito.attempts', array_values($attempts));
                // Persist consumption before network access, resolver calls or a process failure.
                $session->save();

                return new LoginAttempt($entry['state'], $entry['nonce'], $entry['verifier'], $entry['expires'], $entry['redirect_uri']);
            }
        }
        throw new CognitoException('invalid_login_attempt');
    }

    private function clean(#[\SensitiveParameter] Session $session): array
    {
        $stored = $session->get('cognito.attempts', []);
        $entries = array_values(array_filter(is_array($stored) ? $stored : [], fn ($e) => is_array($e) && isset($e['state'],$e['expires'],$e['redirect_uri']) && array_key_exists('verifier', $e) && ($e['verifier'] === null || is_string($e['verifier'])) && array_key_exists('nonce', $e) && ($e['nonce'] === null || is_string($e['nonce'])) && is_int($e['expires']) && $e['expires'] > $this->clock->now()->getTimestamp()));
        $session->put('cognito.attempts', $entries);

        return $entries;
    }
}
