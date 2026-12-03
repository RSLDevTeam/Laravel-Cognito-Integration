<?php

namespace RSL\LaravelCognito\Http\Controllers;

use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Services\RoleSetupLink;

final class InstallerSetupController
{
    public function show(RoleSetupLink $links): mixed
    {
        abort_unless(config('cognito.roles.adapter') === SpatieRoleAdapter::class && ! config('permission.teams'), 404);

        if ($links->installerPending()) {
            return redirect()->route(config('cognito.routes.name_prefix').'role-setup')
                ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }

        return response()->view('cognito::installer-setup')
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
