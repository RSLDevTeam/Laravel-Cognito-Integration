<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Cognito role setup</title>
<style>
    :root { color-scheme: light; --ink: #172039; --muted: #52617a; --line: #dce3ef; --accent: #304dc0; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #f3f5fa; color: var(--ink); font: 1rem/1.55 system-ui, sans-serif; }
    .masthead { background: #172039; color: white; padding: 2.5rem max(1rem, calc((100% - 1000px) / 2)); }
    .masthead p { color: #d5ddf4; max-width: 46ch; margin-bottom: 0; }
    h1 { font-size: clamp(2rem, 5vw, 3rem); letter-spacing: -.045em; line-height: 1.1; margin: 0; }
    h2 { margin: 0; font-size: 1.35rem; letter-spacing: -.02em; }
    main { max-width: 1032px; margin: auto; padding: 1.5rem 1rem 4rem; }
    .card { background: white; border: 1px solid var(--line); border-radius: 16px; padding: clamp(1rem, 3vw, 1.75rem); margin-bottom: 1rem; }
    .card > p, fieldset > p, .note { color: var(--muted); }
    fieldset { min-width: 0; border: 1px solid var(--line); border-radius: 12px; margin: 0; padding: 1rem; }
    legend, label { color: var(--ink); font-weight: 650; }
    legend { padding: 0 .35rem; }
    .settings-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem; margin: 1rem 0; }
    label { display: inline-block; margin-bottom: .25rem; }
    input:not([type=checkbox], [type=radio], [type=hidden]), select { width: 100%; font: inherit; padding: .6rem .7rem; color: var(--ink); background: white; border: 1px solid #a8b5cc; border-radius: 8px; }
    input[type=checkbox], input[type=radio] { accent-color: var(--accent); }
    button { font: inherit; font-weight: 650; padding: .62rem 1rem; color: white; background: var(--accent); border: 1px solid transparent; border-radius: 8px; cursor: pointer; }
    button:disabled { opacity: .55; cursor: not-allowed; }
    .quiet { background: white; color: var(--accent); border-color: #a8b5cc; }
    :focus-visible { outline: 3px solid #526df1; outline-offset: 3px; }
    [role=alert], .notice { padding: .8rem 1rem; border-radius: 8px; background: #eaf0ff; }
    [role=alert] { background: #fff0ee; color: #8b2526; }
    .mapping-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; margin: .75rem 0; background: #f7f9fd; }
    .mapping-row p { margin: 0; }
    .mapping-row button { justify-self: start; }
    .selected-roles { display: flex; flex-wrap: wrap; gap: .45rem; }
    .selected-roles:has(.selected-role) { margin-top: .5rem; }
    .selected-role { display: inline-flex; align-items: center; gap: .35rem; max-width: 100%; padding: .25rem .3rem .25rem .65rem; color: #203b9e; background: #eaf0ff; border-radius: 999px; font-size: .9rem; }
    .selected-role span { overflow-wrap: anywhere; }
    .selected-role button { flex: 0 0 auto; padding: 0; width: 1.5rem; height: 1.5rem; background: transparent; color: inherit; border-radius: 50%; }
    .selected-role button:hover { background: #d8e2ff; }
    .create-role { padding: .8rem; background: #f3f6ff; border-radius: 8px; }
    .create-role summary { cursor: pointer; font-weight: 650; color: var(--accent); }
    .create-role-fields { display: flex; align-items: center; gap: .5rem; }
    .create-role-fields input { flex: 1; min-width: 0; }
    .create-role-fields button { flex: 0 0 auto; }
    .created-role:not([hidden]) { display: flex; align-items: center; justify-content: space-between; gap: .75rem; margin-top: .75rem; padding: .6rem .75rem; background: white; border: 1px solid var(--line); border-radius: 8px; }
    .created-role-name { color: #21644b; font-weight: 650; overflow-wrap: anywhere; }
    .created-role button { flex: 0 0 auto; }
    #create-role-status:empty { display: none; }
    .save-actions { margin-top: 1.25rem; }
    @media (max-width: 650px) { .settings-grid, .mapping-row { grid-template-columns: 1fr; } }
</style></head>
<body>
<header class="masthead">
    <h1>Cognito role setup</h1>
    <p>Set up user sync and connect Cognito role values to roles in {{ config('app.name') }}.</p>
</header>
<main>
    @if (request()->attributes->get('cognito.pending_role_setup'))<p>Setup stays open until you save. Nothing syncs until your settings are saved.</p>
    @elseif (request()->attributes->get('cognito.temporary_role_setup'))<p>This temporary setup session ends when you save the mapping, or 30 minutes after the link was generated.</p>@endif
    @if ($pending)<p>Review these settings for this installation or package update.</p>@endif
    @if (session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<div role="alert">{{ $errors->first() }}</div>@endif
    <fieldset class="card">
        <legend>Do you want to sync users with Cognito?</legend>
        <p><label><input type="radio" name="sync[enabled]" form="cognito-settings" value="1" @checked(old('sync.enabled', $sync['enabled']))> Yes, enable user sync</label></p>
        <p><label><input type="radio" name="sync[enabled]" form="cognito-settings" value="0" @checked(! old('sync.enabled', $sync['enabled']))> No, keep user sync disabled</label></p>
    </fieldset>
    @unless ($databaseReady)
    <section class="card">
        <h2>Database setup</h2>
        <p>Prepare role support for {{ config('app.name') }} and run the pending migrations listed below.</p>
        <p>Review the pending application migrations below. The standard permission-tables migration will also be published and applied if needed. Use a current database backup.</p>
        @if ($migrationPlan['files'] !== [])
            <ul>@foreach ($migrationPlan['files'] as $name => $file)<li>{{ $name }}</li>@endforeach</ul>
        @else
            <p>All currently available migrations are applied. Missing permission tables will be prepared automatically.</p>
        @endif
        <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.initialize') }}">
            @csrf
            <input type="hidden" name="migration_plan" value="{{ $migrationPlan['fingerprint'] }}">
            <button type="submit">Prepare database</button>
        </form>
    </section>
    @endunless
    <section class="card">
        <h2>Sync settings and role mapping</h2>
        <form id="cognito-settings" method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.save') }}">
            @csrf
            <div class="settings-grid">
            <fieldset>
                <legend>Cognito sync</legend>
                <p>This controls future registrations and selected updates. Existing accounts are not automatically uploaded.</p>
                <p><label for="sync-execution">How should sync run?</label><br>
                <select id="sync-execution" name="sync[execution]">
                    <option value="request" @selected(old('sync.execution', $sync['execution']) === 'request')>During website requests — no worker needed</option>
                    <option value="queue" @selected(old('sync.execution', $sync['execution']) === 'queue')>In the background — hosting-managed worker</option>
                </select></p>
                <p>Running during requests can make saves slower. Failed sync attempts are logged without automatic retries; changes in {{ config('app.name') }} are retained. Background mode needs a worker managed through your hosting service.</p>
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
                <p><label><input type="checkbox" name="sync[registration]" value="1" @checked(old('sync.registration', $sync['registration']))> Sync on registration — create a Cognito user for a new {{ config('app.name') }} user</label></p>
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
            </div>
            @unless ($databaseReady)<p class="note">Complete database setup before enabling sync.</p>@endunless
            <fieldset>
                <legend>Cognito role mapping</legend>
                <p>Enter an exact Cognito role value and select the roles it should grant in {{ config('app.name') }}.</p>
                @if ($rolesReady)
                    <details class="create-role" id="create-local-role" data-url="{{ route(config('cognito.routes.name_prefix').'role-setup.roles') }}">
                        <summary>Create a role in {{ config('app.name') }}</summary>
                        <div>
                            <label for="new-role-name">Role name in {{ config('app.name') }}</label>
                            <div class="create-role-fields">
                                <input id="new-role-name" maxlength="128" placeholder="e.g. Content editor">
                                <button class="quiet" type="button" id="create-role-button">Create role</button>
                            </div>
                        </div>
                        <p id="create-role-status" role="status"></p>
                        <div class="created-role" id="created-role" hidden>
                            <span class="created-role-name" role="status"><span aria-hidden="true">✓</span> <span id="created-role-name"></span></span>
                            <button class="quiet" type="button" id="map-created-role">Map role</button>
                        </div>
                    </details>
                @else
                    <p>Prepare the database to create and select roles in {{ config('app.name') }}.</p>
                @endif
                <input type="hidden" name="mappings_present" value="1">
                <p id="empty-role-mappings" @if ($mappingRows !== []) hidden @endif>No role mappings added.</p>
                <div id="role-mapping-rows">
                    @foreach ($mappingRows as $index => $row)
                        @include('cognito::role-mapping-row', ['index' => $index, 'number' => $index + 1, 'source' => $row['source'], 'targets' => $row['targets'] ?? []])
                    @endforeach
                </div>
                <button class="quiet" type="button" id="add-role-mapping" @disabled($roles === [])>Add role mapping</button>
                <p id="no-local-roles" @if ($roles !== []) hidden @endif>Create a role in {{ config('app.name') }} to add your first mapping.</p>
                <noscript><p>Enable JavaScript to add or remove role mappings.</p></noscript>
            </fieldset>
            <template id="role-mapping-template">
                @include('cognito::role-mapping-row', ['index' => '__INDEX__', 'number' => '__NUMBER__', 'source' => '', 'targets' => []])
            </template>
            <div class="save-actions"><button type="submit">Save setup and role mapping</button></div>
        </form>
    </section>
</main>
<script>
(() => {
    const rows = document.getElementById('role-mapping-rows');
    const empty = document.getElementById('empty-role-mappings');
    const template = document.getElementById('role-mapping-template');
    const add = document.getElementById('add-role-mapping');
    const localOptions = template.content.querySelector('[data-role-select]');
    const noLocalRoles = document.getElementById('no-local-roles');
    const createRole = document.getElementById('create-local-role');
    const mapCreatedRole = document.getElementById('map-created-role');
    let nextIndex = rows.children.length;
    const update = () => {
        empty.hidden = rows.children.length !== 0;
        noLocalRoles.hidden = localOptions.options.length > 1;
        add.disabled = !noLocalRoles.hidden || rows.children.length >= 100;
        if (mapCreatedRole) mapCreatedRole.disabled = add.disabled;
    };
    const addRole = (picker, value) => {
        const select = picker.querySelector('[data-role-select]');
        const option = [...select.options].find(item => item.value === value && !item.disabled);
        if (!option || !value) return;

        const selected = picker.querySelector('[data-selected-roles]');
        const tag = document.createElement('span');
        tag.className = 'selected-role';
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = selected.dataset.selectedRoles;
        input.value = value;
        const label = document.createElement('span');
        label.textContent = option.textContent;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.dataset.removeRole = '';
        remove.setAttribute('aria-label', 'Remove ' + option.textContent);
        remove.textContent = '×';
        tag.append(input, label, remove);
        selected.append(tag);
        option.disabled = true;
        select.value = '';
        select.required = false;
    };
    const addMapping = (selectedRole = '') => {
        if (add.disabled) return;
        const fragment = template.content.cloneNode(true);
        const replace = value => value.replaceAll('__INDEX__', String(nextIndex)).replaceAll('__NUMBER__', String(nextIndex + 1));
        fragment.querySelectorAll('*').forEach(element => {
            for (const attribute of ['id', 'name', 'for', 'aria-label', 'data-selected-roles']) {
                if (element.hasAttribute(attribute)) element.setAttribute(attribute, replace(element.getAttribute(attribute)));
            }
        });
        fragment.querySelector('legend').textContent = replace(fragment.querySelector('legend').textContent);
        const picker = fragment.querySelector('[data-role-picker]');
        picker.querySelector('[data-role-select]').required = true;
        addRole(picker, selectedRole);
        rows.append(fragment);
        nextIndex++;
        update();
        rows.lastElementChild.querySelector('input').focus();
    };
    add.addEventListener('click', () => addMapping());
    rows.querySelectorAll('[data-role-picker]').forEach(picker => {
        picker.querySelector('[data-role-select]').required = !picker.querySelector('.selected-role');
    });
    rows.addEventListener('change', event => {
        const select = event.target.closest('[data-role-select]');
        if (select) addRole(select.closest('[data-role-picker]'), select.value);
    });
    rows.addEventListener('click', event => {
        const removeRole = event.target.closest('[data-remove-role]');
        if (removeRole) {
            const tag = removeRole.closest('.selected-role');
            const picker = tag.closest('[data-role-picker]');
            const select = picker.querySelector('[data-role-select]');
            const value = tag.querySelector('input').value;
            const option = [...select.options].find(item => item.value === value);
            if (option) option.disabled = false;
            tag.remove();
            select.required = !picker.querySelector('.selected-role');
            select.focus();
            return;
        }
        const remove = event.target.closest('[data-remove-mapping]');
        if (!remove) return;
        remove.closest('[data-mapping-row]').remove();
        update();
    });
    if (createRole) {
        const input = document.getElementById('new-role-name');
        const button = document.getElementById('create-role-button');
        const status = document.getElementById('create-role-status');
        const created = document.getElementById('created-role');
        const createdName = document.getElementById('created-role-name');
        mapCreatedRole.addEventListener('click', () => addMapping(createdName.textContent));
        const submitRole = async () => {
            const name = input.value.trim();
            if (!name || button.disabled) return;
            button.disabled = true;
            status.textContent = '';
            try {
                const form = document.getElementById('cognito-settings');
                const response = await fetch(createRole.dataset.url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': form.elements._token.value,
                    },
                    body: JSON.stringify({ name }),
                });
                const result = await response.json();
                if (!response.ok) {
                    status.textContent = result.errors?.name?.[0] ?? 'Could not create the role. Refresh setup and try again.';
                    return;
                }
                for (const select of [localOptions, ...rows.querySelectorAll('[data-role-select]')]) {
                    if (![...select.options].some(option => option.value === result.name)) {
                        select.add(new Option(result.name, result.name));
                    }
                }
                input.value = '';
                created.hidden = false;
                createdName.textContent = result.name;
                update();
            } catch {
                status.textContent = 'Could not create the role. Refresh setup and try again.';
            } finally {
                button.disabled = false;
            }
        };
        button.addEventListener('click', submitRole);
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                submitRole();
            }
        });
    }
    update();
})();
</script>
</body></html>
