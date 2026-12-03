<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Unlock Cognito setup</title></head>
<body><main style="max-width:38rem;margin:4rem auto;padding:2rem;font:1rem/1.6 system-ui,sans-serif">
    <h1>Set up Cognito roles</h1>
    @if ($pending)
        <p>Enter the installer code shown during package installation or update. You do not need to log in.</p>
        @if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'setup.unlock') }}">
            @csrf
            <p><label for="installer_code">Installer code</label><br><input id="installer_code" name="installer_code" type="password" autocomplete="off" spellcheck="false" required maxlength="64"></p>
            <button type="submit">Unlock role setup</button>
        </form>
        <p>Setup access lasts 30 minutes. If it expires, enter the same code again. Saving the mapping permanently ends access for this code.</p>
    @else
        <p>There is no pending installer setup. Role mappings have already been saved, or installer setup has not been enabled.</p>
    @endif
    <p><a href="{{ route(config('cognito.routes.name_prefix').'login') }}">Sign in</a></p>
</main></body></html>
