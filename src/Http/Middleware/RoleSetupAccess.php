<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use RSL\LaravelCognito\Services\RoleSetup;

final class RoleSetupAccess
{
    public function __construct(private RoleSetup $setup) {}

    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless($this->setup->canManage($request->user(config('cognito.guard'))), 403);
        abort_unless($this->setup->supportsBrowserRoles(), 422, 'This setup screen requires standard Spatie roles without teams.');
        $response = in_array($request->method(), ['POST', 'PATCH', 'DELETE'], true)
            ? $this->setup->synchronized(function () use ($request, $next) {
                abort_unless($this->setup->canManage($request->user(config('cognito.guard'))), 403);

                return $next($request);
            })
            : $next($request);

        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
