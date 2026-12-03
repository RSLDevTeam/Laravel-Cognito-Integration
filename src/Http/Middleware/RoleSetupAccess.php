<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Services\RoleSetupLink;

final class RoleSetupAccess
{
    public function handle(Request $request, Closure $next): mixed
    {
        $links = app(RoleSetupLink::class);

        return $links->synchronized(function () use ($request, $next, $links) {
            abort_unless(config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams'), 422, 'This setup screen requires standard Spatie roles without teams.');
            if ($request->isMethod('GET') && $request->query->has('setup_token')) {
                $grant = $links->redeem($request->query('setup_token'));
                abort_unless($grant !== null, 403, 'This setup link is invalid, expired or already opened. If setup is unfinished, retrieve the current link from the private setup-link.txt file.');
                $request->session()->regenerate();
                $request->session()->put(RoleSetupLink::SESSION_KEY, $grant);

                return redirect()->route(config('cognito.routes.name_prefix').'role-setup')
                    ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
            }
            $pending = $links->installerPending();
            $temporary = $pending || $links->allows($request->session()->get(RoleSetupLink::SESSION_KEY));
            if (! $temporary) {
                $user = $request->user(config('cognito.guard'));
                abort_unless($user && Gate::forUser($user)->allows('cognito-manage-role-setup'), 403);
            }
            $request->attributes->set('cognito.temporary_role_setup', $temporary);
            $request->attributes->set('cognito.pending_role_setup', $pending);
            $response = $next($request);
            if ($request->attributes->get('cognito.role_mapping_saved') === true) {
                $links->revoke();
                $request->session()->forget(RoleSetupLink::SESSION_KEY);
            }
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        });
    }
}
