<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Services\RoleSetupLink;

final class InstallerSetupController
{
    public function show(RoleSetupLink $links): mixed
    {
        abort_unless(config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams'), 404);

        return response()->view('cognito::installer-setup', ['pending' => $links->installerPending()])
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function unlock(Request $request, RoleSetupLink $links): mixed
    {
        abort_unless(config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams'), 404);
        $grant = $links->claimInstallerCode($request->input('installer_code'));
        if ($grant === null) {
            // Never flash the submitted credential into old input or validation payloads.
            return redirect()->route(config('cognito.routes.name_prefix').'setup')
                ->withErrors(['installer_code' => 'The installer code is invalid or setup is already complete.'])
                ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        $request->session()->regenerate();
        $request->session()->put(RoleSetupLink::SESSION_KEY, $grant);

        return redirect()->route(config('cognito.routes.name_prefix').'role-setup')
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
