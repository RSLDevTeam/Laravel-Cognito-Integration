<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;
use RSL\LaravelCognito\Http\Controllers\InstallerSetupController;
use RSL\LaravelCognito\Http\Controllers\PasswordController;
use RSL\LaravelCognito\Http\Controllers\RoleSetupController;
use RSL\LaravelCognito\Http\Controllers\SettingsController;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\Settings;

/** Automatically protects the web group; API routes keep their own authentication. */
final class ProtectWebRoutes
{
    public function __construct(private Settings $settings, private RequireCognito $authentication) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->settings->get('protect_web_routes') !== true || $this->packageEndpoint($request)) {
            return $this->notice($request, $next($request));
        }

        return $this->notice($request, $this->authentication->handle($request, $next));
    }

    private function notice(Request $request, mixed $response): mixed
    {
        if (! config('cognito.routes.enabled') || ! $request->isMethod('GET') || $request->expectsJson()
            || $request->routeIs(config('cognito.routes.name_prefix').'role-setup*', config('cognito.routes.name_prefix').'setup*')) {
            return $response;
        }
        if (! $response instanceof Response || ! $response->isSuccessful() || ! str_contains($response->headers->get('Content-Type', ''), 'text/html')) {
            return $response;
        }
        $administrator = false;
        if (config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams') && Gate::has('cognito-manage-role-setup')) {
            $user = $request->user($this->settings->get('guard'));
            $administrator = $user && Gate::forUser($user)->allows('cognito-manage-role-setup') && app(RoleSetup::class)->pending();
        }
        if ($administrator) {
            $content = $response->getContent();
            if (is_string($content) && stripos($content, '</body>') !== false) {
                $banner = view('cognito::role-setup-notice')->render();
                $response->setContent(str_ireplace('</body>', $banner.'</body>', $content));
                $response->headers->set('Cache-Control', 'private, no-store');
                $response->headers->remove('Content-Length');
                $response->headers->remove('ETag');
            }
        }

        return $response;
    }

    private function packageEndpoint(Request $request): bool
    {
        $route = $request->route();
        $action = $route->getActionName();
        // Settings always enforce their administrator gate in the controller.
        if (in_array($action, [SettingsController::class.'@show', SettingsController::class.'@update'], true)) {
            return true;
        }
        // Exempt only endpoints that enforce their own administrator gate.
        if (in_array($action, [InstallerSetupController::class.'@show', RoleSetupController::class.'@show', RoleSetupController::class.'@save', RoleSetupController::class.'@initialize', RoleSetupController::class.'@createRole', RoleSetupController::class.'@renameRole', RoleSetupController::class.'@deleteRole'], true)
            && in_array(RoleSetupAccess::class, $route->gatherMiddleware(), true)) {
            return true;
        }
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
