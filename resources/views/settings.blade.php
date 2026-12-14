<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cognito settings</title>
    <style>
        body{margin:0;background:#f4f6f8;color:#17212e;font:16px/1.6 system-ui,sans-serif}main{max-width:780px;margin:3rem auto;padding:2rem;background:white;border-radius:12px}label{display:block;font-weight:600;margin-top:1.2rem}input:not([type=checkbox]),textarea{display:block;box-sizing:border-box;width:100%;padding:.7rem;border:1px solid #8190a2;border-radius:5px;font:inherit}button{margin-top:2rem;padding:.8rem 1.4rem;background:#183e74;color:white;border:0;border-radius:5px;font:inherit}a{color:#183e74}.notice{padding:1rem;background:#edf4fd}fieldset{margin:2rem 0;border:1px solid #ccd4de;padding:1.4rem}legend{font-weight:700}small{display:block;color:#475569}
        .return-to-application button{margin-top:0;padding:.5rem .8rem;background:white;color:#183e74;border:1px solid #8190a2;cursor:pointer}
    </style>
</head>
<body><main>
    @include('cognito::return-to-application')
    <h1>Cognito settings</h1>
    @if($pending)
        <p class="notice" role="status">Cognito setup needs your review after installation or an upgrade. Check the existing values and save to confirm this version. Settings are saved in your application's .env file.</p>
    @endif
    <p>Manage the connection and sign-in behavior for {{ config('app.name', 'your application') }}.</p>
    @if($roleChoices !== null)
        <p><a href="{{ route(config('cognito.routes.name_prefix').'role-setup') }}">Manage role mapping, user sync and AWS credentials</a></p>
    @endif
    <p>Advanced application bindings, route registration and infrastructure options remain in your application's configuration.</p>
    @if(session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())
        <div role="alert"><p>Settings were not saved:</p><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if($roleChoices !== null)
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'settings.roles') }}">
            @csrf
            <fieldset>
                <legend>Roles and setup access</legend>
                @include('cognito::role-choices', $roleChoices)
                <button type="submit">Save role settings</button>
            </fieldset>
        </form>
    @endif
    <form method="post" action="{{ route(config('cognito.routes.name_prefix').'settings.update') }}">
        @csrf
        <fieldset><legend>Connection and sign-in</legend>
        @foreach($fields as $key => [$label, $type, $rules])
            @if($type === 'boolean')
                <input type="hidden" name="{{ $key }}" value="0">
                <label for="{{ $key }}"><input id="{{ $key }}" type="checkbox" name="{{ $key }}" value="1" @checked(old($key, $values[$key]))> {{ $label }}</label>
            @elseif($type === 'list')
                <label for="{{ $key }}">{{ $label }}</label>
                <textarea id="{{ $key }}" name="{{ $key }}" rows="3">{{ is_array(old($key, $values[$key])) ? implode("\n", old($key, $values[$key])) : old($key, $values[$key]) }}</textarea>
            @else
                <label for="{{ $key }}">{{ $label }}</label>
                <input id="{{ $key }}" name="{{ $key }}" type="{{ $type }}" value="{{ old($key, $values[$key]) }}" @if(in_array('required', $rules, true)) required @endif>
            @endif
        @endforeach
        </fieldset>
        <fieldset><legend>Client secret</legend>
            <label for="client_secret">Replace client secret</label>
            <input id="client_secret" name="client_secret" type="password" autocomplete="new-password" maxlength="4096">
            <small>Leave blank to keep the current secret. Saved secrets are never displayed.</small>
            <label><input type="checkbox" name="clear_client_secret" value="1"> Remove the current client secret</label>
        </fieldset>
        <p>Connection changes must match your existing Cognito app client and its allowed callback/logout URLs. Saving does not contact AWS.</p>
        <button type="submit">Save Cognito settings</button>
    </form>
</main></body></html>
