@php
    $selectedDefault = old('default_role', $defaultRole);
    $selectedHighest = old('highest_role', $highestRole);
@endphp
<p><label for="default-role">Default local role</label><br>
    <select id="default-role" name="default_role" aria-describedby="default-role-help">
        <option value="">No default role</option>
        @if (is_string($selectedDefault) && $selectedDefault !== '' && ! in_array($selectedDefault, $defaultRoles, true))
            <option value="{{ $selectedDefault }}" selected>{{ $selectedDefault }} (unavailable)</option>
        @endif
        @foreach ($defaultRoles as $role)
            <option value="{{ $role }}" @selected($selectedDefault === $role)>{{ $role }}</option>
        @endforeach
    </select>
</p>
<p id="default-role-help">Assign this role to new local users without a role and at Cognito sign-in when no mapping applies. Create any missing role under Manage roles in role setup.</p>
<p><label for="highest-role">Highest role for setup access</label><br>
    <select id="highest-role" name="highest_role" aria-describedby="highest-role-help" @required($highestRoles !== []) @disabled($highestRoles === [])>
        <option value="">Choose a highest role</option>
        @foreach ($highestRoles as $role)
            <option value="{{ $role }}" @selected($selectedHighest === $role)>{{ $role }}</option>
        @endforeach
    </select>
</p>
<p id="highest-role-help">Choose a local role you already hold, such as Super Admin, Admin or Administrator. Once saved, only users with that role can access role setup. This role is managed in Laravel. @if ($highestRoles === []) Sign in as a setup administrator with an assigned local role to select it. @endif</p>
