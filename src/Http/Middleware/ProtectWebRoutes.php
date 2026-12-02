<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;
use RSL\LaravelCognito\Http\Controllers\PasswordController;
use RSL\LaravelCognito\Services\Settings;

/** Automatically protects the web group; API routes keep their own authentication. */
final class ProtectWebRoutes
{
    public function __construct(private Settings $settings, private RequireCognito $authentication) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->settings->get('protect_web_routes') !== true || $this->packageEndpoint($request)) {
            return $next($request);
        }

        return $this->authentication->handle($request, $next);
    }

    private function packageEndpoint(Request $request): bool
    {
        $route = $request->route();
        $action = $route->getActionName();
        foreach (['login', 'callback', 'logout', 'signedOut', 'reauthenticate'] as $method) {
            if ($action === AuthenticationController::class.'@'.$method) {
                return true;
            }
        }

        // Password endpoints have their own recent-authentication policy, including
        // controlled local legacy accounts without a Cognito session yet.
        return in_array($action, [PasswordController::class.'@show', PasswordController::class.'@update'], true)
            && in_array(RecentAuthentication::class, $route->gatherMiddleware(), true);
    }
}
