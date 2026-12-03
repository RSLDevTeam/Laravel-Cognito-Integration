<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;
use RSL\LaravelCognito\Http\Controllers\InstallerSetupController;
use RSL\LaravelCognito\Http\Controllers\PasswordController;
use RSL\LaravelCognito\Http\Controllers\RoleSetupController;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
use RSL\LaravelCognito\Services\Settings;

/** Automatically protects the web group; API routes keep their own authentication. */
final class ProtectWebRoutes
{
    public function __construct(private Settings $settings, private RequireCognito $authentication) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (config('cognito.routes.enabled') && config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams')) {
            app(RoleSetupLink::class)->renewExpired();
        }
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
        $installer = config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams') && app(RoleSetupLink::class)->installerPending();
        if ($installer && $response instanceof RedirectResponse && $response->getTargetUrl() === route(config('cognito.routes.name_prefix').'login')) {
            return response()->view('cognito::setup-welcome')->header('Cache-Control', 'no-store');
        }
        if (! $response instanceof Response || ! $response->isSuccessful() || ! str_contains($response->headers->get('Content-Type', ''), 'text/html')) {
            return $response;
        }
        $administrator = false;
        if (! $installer && Gate::has('cognito-manage-role-setup')) {
            $user = $request->user($this->settings->get('guard'));
            $administrator = $user && Gate::forUser($user)->allows('cognito-manage-role-setup') && app(RoleSetup::class)->pending();
        }
        if ($installer || $administrator) {
            $content = $response->getContent();
            if (is_string($content) && stripos($content, '</body>') !== false) {
                $banner = view('cognito::role-setup-notice', ['installer' => $installer])->render();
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
        if (in_array($action, [InstallerSetupController::class.'@show', InstallerSetupController::class.'@unlock'], true)) {
            return true;
        }
        // Setup has its own installer-link or administrator authorization.
        if (in_array($action, array_map(fn ($method) => RoleSetupController::class.'@'.$method, ['show', 'save', 'publish', 'seed', 'prepare', 'migrate']), true)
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
