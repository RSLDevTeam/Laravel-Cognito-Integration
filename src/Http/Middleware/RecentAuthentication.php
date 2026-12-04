<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use RSL\LaravelCognito\Services\Settings;

/** Accepts recent Cognito auth_time or Laravel's successful password confirmation. */
final class RecentAuthentication
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->settings->get('password.enabled') !== true) {
            abort(404);
        }
        $user = $request->user($this->settings->get('guard'));
        if (! $user) {
            return $request->expectsJson() ? response()->json(['error' => 'authentication_required'], 401) : redirect()->route($this->settings->get('routes.name_prefix').'login');
        }
        $session = $request->session();
        $proof = $session->get('cognito.authenticated');
        $cognitoTime = is_array($proof) && ($proof['issuer'] ?? null) === $this->settings->issuer() && ($proof['guard'] ?? null) === $this->settings->get('guard') && ($proof['user'] ?? null) === (string) $user->getAuthIdentifier() ? $session->get('cognito.recent_at', 0) : 0;
        $confirmedUser = $request->user(config('auth.defaults.guard'));
        $localTime = $confirmedUser && get_class($confirmedUser) === get_class($user) && (string) $confirmedUser->getAuthIdentifier() === (string) $user->getAuthIdentifier() ? (int) $session->get('auth.password_confirmed_at', 0) : 0;
        $time = max(is_int($cognitoTime) ? $cognitoTime : 0, $localTime);
        if ($time < time() - $this->settings->integer('password.recent_seconds', 30, 900) || $time > time() + 30) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'recent_authentication_required'], 403);
            }
            $session->put('url.intended', route($this->settings->get('routes.name_prefix').'password', [], false));

            return redirect()->route($this->settings->get('routes.name_prefix').'reauthenticate');
        }

        return $next($request);
    }
}
