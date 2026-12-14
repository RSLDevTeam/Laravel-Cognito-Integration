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
    <select id="highest-role" name="highest_role" aria-describedby="highest-role-help" @required($highestRole !== null) @disabled($highestRoles === [])>
        @if ($highestRole === null)
            <option value="">Use setup permissions</option>
        @endif
        @foreach ($highestRoles as $role)
            <option value="{{ $role }}" @selected($selectedHighest === $role)>{{ $role }}</option>
        @endforeach
    </select>
</p>
<p id="highest-role-help">@if ($highestRole === null) Use setup permissions for access granted by the seeder or your application. @endif A highest role must be a local role you already hold, separate from the default role and the Cognito mappings. @if ($highestRoles === []) Sign in as a setup administrator with an assigned local role to select it. @endif</p>
