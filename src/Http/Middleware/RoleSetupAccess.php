<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Services\RoleSetup;

final class RoleSetupAccess
{
    public function __construct(private RoleSetup $setup) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (! RoleSetup::allowsGuestSetup()) {
            $user = $request->user(config('cognito.guard'));
            abort_unless($user && Gate::forUser($user)->allows('cognito-manage-role-setup'), 403);
        }
        abort_unless(config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams'), 422, 'This setup screen requires standard Spatie roles without teams.');

        $response = in_array($request->method(), ['POST', 'PATCH', 'DELETE'], true)
            ? $this->setup->synchronized(fn () => $next($request))
            : $next($request);

        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
