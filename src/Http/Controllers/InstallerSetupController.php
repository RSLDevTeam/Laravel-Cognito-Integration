<?php

namespace RSL\LaravelCognito\Http\Controllers;

final class InstallerSetupController
{
    public function show(): mixed
    {
        return redirect()->route(config('cognito.routes.name_prefix').'role-setup');
    }
}
