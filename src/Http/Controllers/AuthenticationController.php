<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\SessionManager;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\AuthorizationClient;
use RSL\LaravelCognito\Services\IdTokenVerifier;
use RSL\LaravelCognito\Services\LoginAttemptStore;
use RSL\LaravelCognito\Services\RoleRules;
use RSL\LaravelCognito\Services\SafeRedirect;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;

final class AuthenticationController
{
    public function __construct(private Settings $settings, private AuthorizationClient $oauth, private LoginAttemptStore $attempts, private IdTokenVerifier $verifier, private Factory $auth, private SafeRedirect $redirects) {}

    private function guard(): SessionGuard
    {
        $guard = $this->auth->guard($this->settings->get('guard'));
        if (! $guard instanceof SessionGuard) {
            throw new CognitoException('session_guard_required');
        }

        return $guard;
    }

    private function requireLock(Request $request): void
    {
        $manager = app(SessionManager::class);
        $driver = config('session.driver');
        $lockStore = $manager->blockDriver() ?? config('cache.default');
        $lockDriver = config('cache.stores.'.$lockStore.'.driver');
        if (! $request->hasSession() || ! in_array($driver, ['file', 'database', 'redis'], true) || ! in_array($lockDriver, ['file', 'database', 'redis'], true) || (($request->route()->locksFor() ?? ($manager->shouldBlock() ? $manager->defaultRouteBlockLockSeconds() : 0)) < 120)) {
            throw new CognitoException('session_lock_required');
        }
    }

    public function login(Request $request): RedirectResponse|Response
    {
        try {
            $this->requireLock($request);
            $this->guard();

            return new RedirectResponse($this->oauth->authorizationUrl($this->attempts->create($request->session())));
        } catch (\Throwable) {
            return $this->failure();
        }
    }

    public function reauthenticate(Request $request): RedirectResponse|Response
    {
        try {
            $this->requireLock($request);

            return new RedirectResponse($this->oauth->authorizationUrl($this->attempts->create($request->session()), true));
        } catch (\Throwable) {
            return $this->failure();
        }
    }

    public function callback(Request $request): RedirectResponse|Response
    {
        try {
            $this->requireLock($request);
            $guard = $this->guard();
            $attempt = $this->attempts->consume($request->session(), $request->query('state'));
            if ($request->query->has('error')) {
                throw new CognitoException('authorization_denied');
            }
            $code = $request->query('code');
            if (! is_string($code)) {
                throw new CognitoException('invalid_code');
            }
            $identity = $this->verifier->verify($this->oauth->exchange($code, $attempt), $attempt->nonce);
            // Resolve application bindings only after cryptographic and protocol verification.
            app(RoleRules::class)->assertAllowed($identity);
            $user = app(SyncContext::class)->inbound(fn () => app(UserResolver::class)->resolve($identity));
            if (! app(AccessPolicy::class)->allows($user, $identity)) {
                throw new CognitoException('access_denied');
            }
            $fallback = $this->redirects->local($this->settings->get('fallback'));
            if ($user instanceof Model && $user->wasRecentlyCreated && $this->settings->get('first_login_redirect')) {
                $fallback = $this->redirects->local($this->settings->get('first_login_redirect'), $fallback);
            }
            $destination = $this->redirects->local($request->session()->pull('url.intended'), $fallback);
            $guard->login($user);
            $request->session()->regenerate();
            $request->session()->forget('auth.password_confirmed_at');
            $request->session()->put('cognito.authenticated', ['user' => (string) $user->getAuthIdentifier(), 'issuer' => $identity->issuer, 'subject' => $identity->subject, 'guard' => $this->settings->get('guard')]);
            // Only an actual recent Cognito authentication qualifies for sensitive actions.
            $authTime = $identity->claim('auth_time');
            if (is_int($authTime) && $authTime <= time() + 30 && $authTime >= time() - (int) $this->settings->get('password.recent_seconds', 300)) {
                $request->session()->put('cognito.recent_at', $authTime);
            } else {
                $request->session()->forget('cognito.recent_at');
            }

            return (new RedirectResponse($destination))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        } catch (\Throwable) {
            return $this->failure();
        }
    }

    public function logout(Request $request): RedirectResponse|Response
    {
        $this->requireLock($request);
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        try {
            return new RedirectResponse($this->oauth->logoutUrl());
        } catch (\Throwable) {
            return response()->view('cognito::signed-out', ['remoteUnavailable' => true]);
        }
    }

    public function signedOut(): Response
    {
        return response()->view('cognito::signed-out', ['remoteUnavailable' => false]);
    }

    private function failure(): Response
    {
        // Never render, log, chain or flash provider text, tokens, request URLs or host exceptions.
        return response()->view('cognito::error', [], 403)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
