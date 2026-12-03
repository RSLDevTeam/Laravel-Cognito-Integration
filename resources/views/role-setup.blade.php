<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Cognito role setup</title>
<style>body{font:1rem/1.6 system-ui,sans-serif;color:#172033;background:#f6f8fb;margin:0}main{max-width:850px;margin:3rem auto;padding:2rem;background:white;border-radius:12px}section{padding:1rem 0;border-bottom:1px solid #dde3ec}button{padding:.65rem 1rem;cursor:pointer}input,select{font:inherit;max-width:100%;padding:.4rem}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:.6rem;border-bottom:1px solid #dde3ec}form{margin:1rem 0}a{color:#1d4ed8}</style></head>
<body><main>
    <h1>Cognito role setup</h1>
    <p>Configure Cognito sync and choose which local roles each Cognito role can grant. Publishing, seeding and saving require separate actions.</p>
    @if (request()->attributes->get('cognito.temporary_role_setup'))<p>This temporary setup session ends when you save the mapping, or 30 minutes after the link was generated.</p>@endif
    @if ($pending)<p>Review these settings for this installation or package update.</p>@endif
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<div role="alert">{{ $errors->first() }}</div>@endif
    <section>
        <h2>1. Prepare role support</h2>
        <p>Prepare Spatie's permission files and the role seeder, and add role support to your application's user model if needed. Existing files and custom role implementations are preserved.</p>
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.prepare') }}">@csrf<button type="submit">Prepare role support</button></form>
        <p>Copy the standard role seeder into your application. Existing files are preserved.</p>
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.publish') }}">@csrf<button type="submit">Publish role seeder</button></form>
    </section>
    <section>
        <h2>2. Review and run migrations</h2>
        <p>These pending migrations include your application's database changes as well as Cognito and permission tables. Review the list before continuing. Use a current database backup.</p>
        @if ($migrationPlan['files'] === [])
            <p>All available migrations are applied. If permission files are missing, prepare role support first.</p>
        @else
            <ul>@foreach ($migrationPlan['files'] as $name => $file)<li>{{ $name }}</li>@endforeach</ul>
            <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.migrate') }}">
                @csrf
                <input type="hidden" name="migration_plan" value="{{ $migrationPlan['fingerprint'] }}">
                <button type="submit">Run these migrations</button>
            </form>
        @endif
    </section>
    <section>
        <h2>3. Seed local roles</h2>
        <p>Create the standard local roles. Run your permission migrations first. This does not assign roles to users.</p>
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.seed') }}">@csrf<button type="submit">Seed roles</button></form>
    </section>
    <section>
        <h2>4. Configure sync and role mapping</h2>
        <p>Leave a selection empty to grant nothing. You can select multiple local roles. Administrator and preserved roles cannot be granted here.</p>
        <p>Saving replaces the active mapping for future sign-ins. Existing user assignments stay as they are until their next sign-in.</p>
        @if ($roles === [])<p>No eligible local roles found. Seed roles or create them in your application first.</p>@endif
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.save') }}">
            @csrf
            <fieldset>
                <legend>Cognito sync</legend>
                <p>Do you want to sync users with Cognito?</p>
                <p><label><input type="radio" name="sync[enabled]" value="1" @checked(old('sync.enabled', $sync['enabled']))> Yes, enable user sync</label></p>
                <p><label><input type="radio" name="sync[enabled]" value="0" @checked(! old('sync.enabled', $sync['enabled']))> No, keep user sync disabled</label></p>
                <p>This controls future registrations and selected updates. Existing accounts are not automatically uploaded.</p>
                <p><label for="sync-execution">How should sync run?</label><br>
                <select id="sync-execution" name="sync[execution]">
                    <option value="request" @selected(old('sync.execution', $sync['execution']) === 'request')>During website requests — no worker needed</option>
                    <option value="queue" @selected(old('sync.execution', $sync['execution']) === 'queue')>In the background — hosting-managed worker</option>
                </select></p>
                <p>Running during requests can make saves slower. Failed sync attempts are logged without automatic retries; local changes are retained. Background mode needs a worker managed through your hosting service.</p>
                <p><label for="aws-region">AWS region</label><br><input id="aws-region" name="sync[region]" value="{{ old('sync.region', $sync['region']) }}" placeholder="eu-west-2" maxlength="64"></p>
                <p><label for="user-pool">User pool ID</label><br><input id="user-pool" name="sync[pool_id]" value="{{ old('sync.pool_id', $sync['pool_id']) }}" placeholder="eu-west-2_Example" maxlength="128"></p>
                <p>Use the same region and user pool as this application's Cognito sign-in.</p>
            </fieldset>
            <fieldset>
                <legend>AWS credentials</legend>
                <p>Keys are encrypted using your application's encryption key and are never displayed after saving.</p>
                @if ($hasCredentials)<p>Credentials are already saved. Leave both fields blank to keep them.</p>@else<p>Enter both keys, or leave both blank to use the server's existing AWS identity.</p>@endif
                <p><label for="aws-access-key">Access key</label><br><input id="aws-access-key" name="aws_access_key" type="password" autocomplete="new-password" maxlength="128"></p>
                <p><label for="aws-secret-key">Secret key</label><br><input id="aws-secret-key" name="aws_secret_key" type="password" autocomplete="new-password" maxlength="256"></p>
                <p><label><input type="checkbox" name="sync[clear_credentials]" value="1"> Remove saved keys and use the server's AWS identity</label></p>
            </fieldset>
            <fieldset>
                <legend>Sync triggers</legend>
                <input type="hidden" name="sync[registration]" value="0">
                <p><label><input type="checkbox" name="sync[registration]" value="1" @checked(old('sync.registration', $sync['registration']))> Sync on registration — create a Cognito user for a new Laravel user</label></p>
                <input type="hidden" name="sync[profile]" value="0">
                <p><label><input type="checkbox" name="sync[profile]" value="1" @checked(old('sync.profile', $sync['profile']))> Sync on profile update</label></p>
            </fieldset>
            <fieldset>
                <legend>Role sync</legend>
                <input type="hidden" name="sync[roles]" value="0">
                <p><label><input type="checkbox" name="sync[roles]" value="1" @checked(old('sync.roles', $sync['roles']))> Enable role sync to Cognito</label></p>
                <p><label for="role-attribute">Destination attribute</label><br><input id="role-attribute" name="sync[role_attribute]" value="{{ old('sync.role_attribute', $sync['role_attribute']) }}" required maxlength="128" placeholder="custom:user_role"></p>
                <p>The custom attribute must already exist in your user pool. Role sync uses the mapping below.</p>
            </fieldset>
            <p>Complete the migration step before enabling sync. Running sync during requests needs no queue worker. Long-running application processes may need a hosting restart after role support or settings change.</p>
            <table><thead><tr><th scope="col">Cognito role</th><th scope="col">Local roles</th></tr></thead><tbody>
            @foreach (array_merge($sources, ['']) as $index => $source)
                <tr><td><input aria-label="Cognito role {{ $index + 1 }}" name="mappings[{{ $index }}][source]" value="{{ old('mappings.'.$index.'.source', $source) }}" maxlength="128" placeholder="Another Cognito role"></td>
                <td><select multiple aria-label="Local roles for row {{ $index + 1 }}" name="mappings[{{ $index }}][targets][]">
                    @foreach ($roles as $role)<option value="{{ $role }}" @selected(in_array($role, (array) old('mappings.'.$index.'.targets', $map[$source] ?? []), true))>{{ $role }}</option>@endforeach
                </select></td></tr>
            @endforeach
            </tbody></table>
            <button type="submit">Save setup and role mapping</button>
        </form>
    </section>
</main></body></html>
