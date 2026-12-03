<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Change Cognito password</title></head>
<body>
<main>
    <h1>Change Cognito password</h1>
    <p>Choose a new password that meets your organisation’s password policy.</p>
    @if (session('status')) <p role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <div role="alert">{{ $errors->first() }}</div> @endif
    <form method="post" action="{{ route(config('cognito.routes.name_prefix').'password.update') }}">
        @csrf
        <p><label for="password">New password</label><br><input id="password" name="password" type="password" autocomplete="new-password" required maxlength="256"></p>
        <p><label for="password_confirmation">Confirm new password</label><br><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required maxlength="256"></p>
        <button type="submit">Change password</button>
    </form>
</main>
</body>
</html>
