<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use RSL\LaravelCognito\Services\Settings;

final class RequireCognito
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next): mixed
    {
        foreach ($this->settings->get('public_routes', []) as $pattern) {
            if ($request->routeIs($pattern)) {
                return $next($request);
            }
        }
        foreach ($this->settings->get('public_paths', []) as $pattern) {
            if (is_string($pattern) && $pattern !== '' && $request->is($pattern === '/' ? '/' : ltrim($pattern, '/'))) {
                return $next($request);
            }
        }
        $guard = $this->settings->get('guard');
        $user = $request->user($guard);
        $proof = $request->hasSession() ? $request->session()->get('cognito.authenticated') : null;
        if ($user && is_array($proof) && ($proof['guard'] ?? null) === $guard && ($proof['user'] ?? null) === (string) $user->getAuthIdentifier()) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            return response()->json(['error' => 'cognito_authentication_required'], 401);
        }
        if ($request->hasSession() && $request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->getRequestUri());
        }

        return redirect()->route($this->settings->get('routes.name_prefix').'login');
    }
}
