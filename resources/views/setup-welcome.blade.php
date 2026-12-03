<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Cognito setup available</title></head>
<body><main style="max-width:38rem;margin:4rem auto;padding:2rem;font:1rem/1.6 system-ui,sans-serif">
    <h1>Welcome</h1>
    <p><a href="{{ route(config('cognito.routes.name_prefix').'login') }}">Sign in to continue</a></p>
    <p>Cognito role setup is available after installation or an update. Open setup to choose whether to sync users and configure role mapping.</p>
    @include('cognito::role-setup-notice', ['installer' => true])
</main></body></html>
