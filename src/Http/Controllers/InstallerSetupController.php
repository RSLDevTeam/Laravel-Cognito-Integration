<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\WebsiteSettings;

final class InstallerSetupController
{
    public function show(Request $request): mixed
    {
        if (WebsiteSettings::canManage($request) && app(WebsiteSettings::class)->pending()) {
            return redirect()->route(config('cognito.routes.name_prefix').'settings');
        }
        $user = $request->user(config('cognito.guard'));
        abort_unless(app(RoleSetup::class)->canManage($user), 403);

        return redirect()->route(config('cognito.routes.name_prefix').'role-setup');
    }
}
