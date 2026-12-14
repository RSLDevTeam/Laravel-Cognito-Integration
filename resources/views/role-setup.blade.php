<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Cognito role setup</title>
<style>
    :root { color-scheme: light; --ink: #172039; --muted: #52617a; --line: #dce3ef; --accent: #304dc0; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #f3f5fa; color: var(--ink); font: 1rem/1.55 system-ui, sans-serif; }
    .masthead { background: #172039; color: white; padding: 2.5rem max(1rem, calc((100% - 1000px) / 2)); }
    .masthead p { color: #d5ddf4; max-width: 46ch; margin-bottom: 0; }
    .masthead .return-to-application { margin-bottom: 1.25rem; }
    .masthead .return-to-application button { color: white; background: transparent; border-color: #a8b5cc; }
    h1 { font-size: clamp(2rem, 5vw, 3rem); letter-spacing: -.045em; line-height: 1.1; margin: 0; }
    h2 { margin: 0; font-size: 1.35rem; letter-spacing: -.02em; }
    main { max-width: 1032px; margin: auto; padding: 1.5rem 1rem 4rem; }
    .card { background: white; border: 1px solid var(--line); border-radius: 16px; padding: clamp(1rem, 3vw, 1.75rem); margin-bottom: 1rem; }
    .card > p, fieldset > p, .note { color: var(--muted); }
    fieldset { min-width: 0; border: 1px solid var(--line); border-radius: 12px; margin: 0; padding: 1rem; }
    legend, label { color: var(--ink); font-weight: 650; }
    legend { padding: 0 .35rem; }
    .settings-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem; margin: 1rem 0; }
    .sign-in-urls { grid-column: 1 / -1; }
    label { display: inline-block; margin-bottom: .25rem; }
    input:not([type=checkbox], [type=radio], [type=hidden]), select { width: 100%; font: inherit; padding: .6rem .7rem; color: var(--ink); background: white; border: 1px solid #a8b5cc; border-radius: 8px; }
    input[type=checkbox], input[type=radio] { accent-color: var(--accent); }
    button { font: inherit; font-weight: 650; padding: .62rem 1rem; color: white; background: var(--accent); border: 1px solid transparent; border-radius: 8px; cursor: pointer; }
    button:disabled { opacity: .55; cursor: not-allowed; }
    .quiet { background: white; color: var(--accent); border-color: #a8b5cc; }
    :focus-visible { outline: 3px solid #526df1; outline-offset: 3px; }
    [role=alert], .notice { padding: .8rem 1rem; border-radius: 8px; background: #eaf0ff; }
    [role=alert] { background: #fff0ee; color: #8b2526; }
    .mapping-row { margin: .75rem 0; background: #f7f9fd; }
    .mapping-summary { min-width: 0; overflow-wrap: anywhere; }
    .mapping-summary span { display: block; color: var(--muted); }
    .mapping-fields:not([hidden]) { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; margin-top: .75rem; }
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
    .add-mapping-fields { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: end; gap: .5rem; }
    .add-mapping-fields input { display: block; }
    .add-mapping-fields button { padding-block: .6rem; }
    .local-roles { list-style: none; padding: 0; }
    .local-roles:empty { display: none; }
    .local-role { padding: .6rem; margin-top: .5rem; background: white; border-radius: 8px; }
    .local-role-heading { display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
    .local-role-heading span { min-width: 0; overflow-wrap: anywhere; }
    .local-role-menu { position: relative; flex: 0 0 auto; }
    .local-role-menu summary { display: grid; place-items: center; min-width: 44px; height: 44px; list-style: none; border: 1px solid var(--line); border-radius: 8px; }
    .local-role-menu summary::-webkit-details-marker { display: none; }
    .local-role-menu[open] summary { background: #eaf0ff; }
    .local-role-menu-items { position: absolute; z-index: 2; inset-inline-end: 0; top: calc(100% + .25rem); display: grid; width: max-content; min-width: 10rem; padding: .25rem; background: white; border: 1px solid var(--line); border-radius: 8px; box-shadow: 0 .4rem 1rem #17203920; }
    .local-role-menu-items button { min-height: 44px; padding: .5rem .75rem; text-align: start; color: var(--ink); background: white; }
    .local-role-menu-items button:hover { background: #f3f6ff; }
    .local-role-menu-items :is([data-role-action=delete], [data-remove-mapping]) { color: #8b2526; }
    .local-role-edit { margin-top: .5rem; }
    .local-role-edit label { display: block; }
    .local-role-actions { display: flex; flex-wrap: wrap; gap: .4rem; margin-top: .5rem; }
    #create-role-status:empty { display: none; }
    .save-actions { margin-top: 1.25rem; }
    @media (max-width: 650px) { .settings-grid, .mapping-fields:not([hidden]) { grid-template-columns: 1fr; } }
    @media (max-width: 400px) { .add-mapping-fields { grid-template-columns: 1fr; } }
</style></head>
<body>
<header class="masthead">
    @include('cognito::return-to-application')
    <h1>Cognito role setup</h1>
    <p>Set up user sync and connect Cognito role values to roles in {{ config('app.name') }}.</p>
</header>
<main>
    @if ($pending)<p>Review these settings for this installation or package update.</p>@endif
    @if (session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<div role="alert">{{ $errors->first() }}</div>@endif
    <fieldset class="card">
        <legend>Do you want to sync users with Cognito?</legend>
        <p><label><input type="radio" name="sync[enabled]" form="cognito-settings" value="1" @checked(old('sync.enabled', $sync['enabled']))> Yes, enable user sync</label></p>
        <p><label><input type="radio" name="sync[enabled]" form="cognito-settings" value="0" @checked(! old('sync.enabled', $sync['enabled']))> No, keep user sync disabled</label></p>
    </fieldset>
    <section class="card" aria-labelledby="database-setup">
        <h2 id="database-setup">Database setup</h2>
        @if ($databaseReady && empty($migrationPlan['files']))
            <p><strong>Database setup done.</strong> The role and permission tables are ready. Create a role or select an existing role below.</p>
            @if ($migrationPlan !== null)
                <details>
                    <summary>What database setup prepares</summary>
                    <p>Setup adds Spatie role support to the user model and applies the Cognito and permission migrations needed to store identities and roles. It does not assign roles or send data to Cognito.</p>
                </details>
            @endif
        @elseif ($migrationPlan !== null)
            <p>Prepare the local database so this app can store roles and link them to Cognito role values.</p>
            <ul>
                <li>Add Spatie role support to the user model and publish missing permission files when needed.</li>
                <li>Apply the listed Cognito and permission migrations. If no permission migration exists, setup can publish and apply the standard one.</li>
                <li>Roles and permissions are managed separately. Setup does not assign roles to users or send data to Cognito.</li>
            </ul>
            @if ($migrationPlan['files'] !== [])
                <p>Pending setup migrations:</p>
                <ul>@foreach (array_keys($migrationPlan['files']) as $migration)<li><code>{{ $migration }}</code></li>@endforeach</ul>
            @endif
            <form method="post" action="{{ route(config('cognito.routes.name_prefix').'role-setup.initialize') }}">
                @csrf
                <input type="hidden" name="migration_plan" value="{{ $migrationPlan['fingerprint'] }}">
                <button type="submit">Prepare database</button>
            </form>
        @else
            <p>From your application directory, run <code>php artisan cognito:setup --roles</code>. Review the published migrations and run <code>php artisan migrate</code> before enabling role mapping.</p>
        @endif
    </section>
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
            <fieldset class="sign-in-urls">
                <legend>Cognito sign-in URLs</legend>
                <p>Add these exact values to your Cognito app client's allowed callback and sign-out URLs.</p>
                <p><label for="setup-callback-url">Callback URL</label><br>
                    <input id="setup-callback-url" type="url" value="{{ $callbackUrl }}" placeholder="Not configured" @if ($canEditLocalUrls) name="local_urls[callback_uri]" maxlength="2048" @else readonly @endif>
                </p>
                <p><label for="setup-logout-url">Sign-out URL</label><br>
                    <input id="setup-logout-url" type="url" value="{{ $logoutUrl }}" placeholder="Not configured" @if ($canEditLocalUrls) name="local_urls[logout_uri]" maxlength="2048" @else readonly @endif>
                </p>
                @if ($canEditLocalUrls)
                    <p>Use <code>localhost</code> or <code>127.0.0.1</code> with this app's callback and sign-out paths. Leave a field blank to use the app's configured URL.</p>
                @elseif ($canEditConnection)
                    <p><a href="{{ route(config('cognito.routes.name_prefix').'settings') }}#callback_uri">Edit URLs in Cognito settings</a>.</p>
                @else
                    <p>Set these in your app's <code>COGNITO_CALLBACK_URI</code> and <code>COGNITO_LOGOUT_URI</code> settings.</p>
                @endif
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
                <p>The custom attribute must already exist in your user pool. Each checked mapping below can write its role to Cognito. Unchecking it leaves any existing Cognito value in place.</p>
            </fieldset>
            </div>
            <fieldset>
                <legend>Cognito role mapping</legend>
                <p><label for="role-claim">Cognito role attribute at sign-in</label><br>
                    <input id="role-claim" name="role_claim" value="{{ $roleClaim }}" placeholder="{{ $configuredRoleClaim }}" maxlength="128" aria-describedby="role-claim-help">
                </p>
                <p id="role-claim-help">Enter the custom attribute from the Cognito ID token, such as <code>custom:user_role</code>. Leave blank to use the app setting (<code>{{ $configuredRoleClaim }}</code>).</p>
                <p>Enter the exact Cognito role value and choose the existing local roles to assign. This app saves the assignments when the user signs in.</p>
                @include('cognito::role-choices')
                @if ($rolesReady)
                    <details class="create-role" id="create-local-role" data-url="{{ route(config('cognito.routes.name_prefix').'role-setup.roles') }}" data-app-name="{{ config('app.name') }}">
                        <summary>Manage roles in {{ config('app.name') }}</summary>
                        <div>
                            <label for="new-role-name">Role name in {{ config('app.name') }}</label>
                            <div class="create-role-fields">
                                <input id="new-role-name" maxlength="128" placeholder="e.g. Content editor">
                                <button class="quiet" type="button" id="create-role-button">Create role</button>
                            </div>
                        </div>
                        <p id="create-role-status" role="status"></p>
                        <ul class="local-roles" id="local-role-list"></ul>
                        <template id="local-role-template">
                            <li class="local-role">
                                <div class="local-role-heading">
                                    <span data-role-label></span>
                                    <details class="local-role-menu">
                                        <summary data-role-menu-toggle><span aria-hidden="true">⋯</span></summary>
                                        <div class="local-role-menu-items">
                                            <button type="button" data-role-action="map">Map role</button>
                                            <button type="button" data-role-action="edit">Edit name</button>
                                            <button type="button" data-role-action="delete">Delete role</button>
                                        </div>
                                    </details>
                                </div>
                                <div class="local-role-edit" data-role-edit hidden>
                                    <label>Local role name <input maxlength="128" data-local-name></label>
                                    <div class="local-role-actions">
                                        <button class="quiet" type="button" data-role-action="rename">Save name</button>
                                        <button class="quiet" type="button" data-role-action="cancel">Cancel</button>
                                    </div>
                                </div>
                            </li>
                        </template>
                    </details>
                @else
                    <p>Prepare the database to create and select roles in {{ config('app.name') }}.</p>
                @endif
                <input type="hidden" name="mappings_present" value="1">
                <p id="empty-role-mappings" @if ($mappingRows !== []) hidden @endif>No role mappings added.</p>
                <div id="role-mapping-rows">
                    @foreach ($mappingRows as $index => $row)
                        @include('cognito::role-mapping-row', ['index' => $index, 'number' => $index + 1, 'source' => $row['source'], 'targets' => $row['targets'] ?? [], 'syncToCognito' => $row['sync_to_cognito'] ?? true])
                    @endforeach
                </div>
                <div class="add-mapping-fields">
                    <div>
                        <label for="new-cognito-role">Cognito role</label>
                        <input id="new-cognito-role" type="text" placeholder="e.g. course_editor" maxlength="128">
                    </div>
                    <button class="quiet" type="button" id="add-role-mapping" @disabled($roles === [])>Add role mapping</button>
                </div>
                <p id="no-local-roles" @if ($roles !== []) hidden @endif>Create a role in {{ config('app.name') }} to add your first mapping.</p>
                <noscript><p>Enable JavaScript to add or remove role mappings.</p></noscript>
            </fieldset>
            <template id="role-mapping-template">
                @include('cognito::role-mapping-row', ['index' => '__INDEX__', 'number' => '__NUMBER__', 'source' => '', 'targets' => [], 'syncToCognito' => true])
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
    const cognitoRole = document.getElementById('new-cognito-role');
    const localOptions = template.content.querySelector('[data-role-select]');
    const noLocalRoles = document.getElementById('no-local-roles');
    const createRole = document.getElementById('create-local-role');
    let nextIndex = rows.children.length;
    const showMappingSummary = row => {
        const source = row.querySelector('[data-mapping-fields] input').value.trim();
        const targets = [...row.querySelectorAll('.selected-role input')].map(input => input.value);
        row.querySelector('[data-mapping-label]').textContent = source || 'New mapping';
        row.querySelector('[data-mapping-targets]').textContent = targets.join(', ') || 'No local roles selected';
        row.querySelector('[data-mapping-menu]').setAttribute('aria-label', source ? 'Actions for mapping ' + source : 'Actions for new mapping');
    };
    const update = () => {
        [...rows.children].forEach(showMappingSummary);
        empty.hidden = rows.children.length !== 0;
        noLocalRoles.hidden = [...localOptions.options].some(option => option.value && !option.disabled);
        add.disabled = !noLocalRoles.hidden || rows.children.length >= 100;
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
    const addMapping = (selectedRole = '', source = '') => {
        if (add.disabled) return;
        const fragment = template.content.cloneNode(true);
        const replace = value => value.replaceAll('__INDEX__', String(nextIndex)).replaceAll('__NUMBER__', String(nextIndex + 1));
        fragment.querySelectorAll('*').forEach(element => {
            for (const attribute of ['id', 'name', 'for', 'aria-label', 'data-selected-roles']) {
                if (element.hasAttribute(attribute)) element.setAttribute(attribute, replace(element.getAttribute(attribute)));
            }
        });
        fragment.querySelector('legend').textContent = replace(fragment.querySelector('legend').textContent);
        const sourceField = fragment.querySelector('input');
        sourceField.value = source;
        const picker = fragment.querySelector('[data-role-picker]');
        picker.querySelector('[data-role-select]').required = true;
        addRole(picker, selectedRole);
        fragment.querySelector('[data-mapping-fields]').hidden = false;
        rows.append(fragment);
        nextIndex++;
        update();
        (source ? picker.querySelector('[data-role-select]') : sourceField).focus();
    };
    const addCognitoRole = () => {
        if (add.disabled) return;
        const source = cognitoRole.value.trim();
        cognitoRole.setCustomValidity(source ? '' : 'Enter a Cognito role value.');
        if (!cognitoRole.reportValidity()) return;
        addMapping('', source);
        cognitoRole.value = '';
    };
    add.addEventListener('click', addCognitoRole);
    cognitoRole.addEventListener('input', () => cognitoRole.setCustomValidity(''));
    cognitoRole.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            addCognitoRole();
        }
    });
    rows.querySelectorAll('[data-role-picker]').forEach(picker => {
        picker.querySelector('[data-role-select]').required = !picker.querySelector('.selected-role');
    });
    rows.addEventListener('change', event => {
        const select = event.target.closest('[data-role-select]');
        if (select) addRole(select.closest('[data-role-picker]'), select.value);
        showMappingSummary(event.target.closest('[data-mapping-row]'));
    });
    rows.addEventListener('invalid', event => {
        const fields = event.target.closest('[data-mapping-fields]');
        if (fields) fields.hidden = false;
    }, true);
    rows.addEventListener('click', event => {
        const row = event.target.closest('[data-mapping-row]');
        if (!row) return;
        const fields = row.querySelector('[data-mapping-fields]');
        const toggle = row.querySelector('[data-mapping-menu]');
        if (event.target.closest('[data-edit-mapping]')) {
            toggle.parentElement.open = false;
            fields.hidden = false;
            fields.querySelector('input').focus();
            return;
        }
        if (event.target.closest('[data-done-mapping]')) {
            if (![...fields.querySelectorAll('input, select')].every(field => field.reportValidity())) return;
            showMappingSummary(row);
            fields.hidden = true;
            toggle.focus();
            return;
        }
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
            showMappingSummary(row);
            select.focus();
            return;
        }
        const remove = event.target.closest('[data-remove-mapping]');
        if (!remove) return;
        row.remove();
        update();
        cognitoRole.focus();
    });
    document.addEventListener('click', event => {
        for (const menu of document.querySelectorAll('.local-role-menu[open]')) {
            if (!menu.contains(event.target)) menu.open = false;
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const menu = event.target.closest('.local-role-menu[open]');
        if (menu) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
    if (createRole) {
        const input = document.getElementById('new-role-name');
        const button = document.getElementById('create-role-button');
        const status = document.getElementById('create-role-status');
        const list = document.getElementById('local-role-list');
        const roleTemplate = document.getElementById('local-role-template');
        const options = () => [localOptions, document.getElementById('default-role'), ...rows.querySelectorAll('[data-role-select]')];
        const findLocalRole = name => [...list.children].find(row => row.dataset.localRole === name);
        const findOption = (select, name) => [...select.options].find(option => option.value === name);
        const setMappingOption = (select, name, mappable) => {
            const option = findOption(select, name) ?? select.appendChild(new Option(name, name));
            option.textContent = mappable ? name : name + ' (local only)';
            option.disabled = !mappable;
        };
        const setRoleName = (row, name) => {
            row.dataset.localRole = name;
            row.querySelector('[data-role-label]').textContent = name;
            row.querySelector('[data-local-name]').value = name;
            row.querySelector('[data-role-menu-toggle]').setAttribute('aria-label', 'Actions for ' + name);
        };
        const showRole = (name, mappable) => {
            const row = roleTemplate.content.firstElementChild.cloneNode(true);
            setRoleName(row, name);
            if (!mappable) {
                row.dataset.localOnly = '';
                const menu = row.querySelector('.local-role-menu');
                const label = document.createElement('span');
                label.textContent = 'Managed in ' + createRole.dataset.appName;
                menu.replaceWith(label);
                row.querySelector('[data-role-edit]').remove();
            }
            list.append(row);
        };
        [...localOptions.options].filter(option => option.value).forEach(option => showRole(option.value, !option.disabled));
        const requestRole = async (method, payload) => {
            const form = document.getElementById('cognito-settings');
            const response = await fetch(createRole.dataset.url, {
                method,
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.elements._token.value,
                },
                body: JSON.stringify(payload),
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.errors?.name?.[0] ?? result.errors?.role?.[0] ?? 'Could not change the role. Refresh setup and try again.');
            }
            return result;
        };
        const submitRole = async () => {
            const name = input.value.trim();
            if (!name || button.disabled) return;
            button.disabled = true;
            status.textContent = '';
            try {
                const { name: saved, mappable } = await requestRole('POST', { name });
                const existing = findLocalRole(saved);
                if (!existing || (mappable && existing.hasAttribute('data-local-only'))) {
                    options().forEach(select => setMappingOption(select, saved, mappable));
                    existing?.remove();
                    showRole(saved, mappable);
                }
                input.value = '';
                status.textContent = 'Local role saved: ' + saved;
                update();
                input.focus();
            } catch (error) {
                status.textContent = error.message;
            } finally {
                button.disabled = false;
            }
        };
        list.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.matches('[data-local-name]')) {
                event.preventDefault();
                event.target.closest('[data-local-role]').querySelector('[data-role-action="rename"]').click();
            }
        });
        list.addEventListener('click', async event => {
            const control = event.target.closest('[data-role-action]');
            if (!control) return;
            const row = control.closest('[data-local-role]');
            const role = row.dataset.localRole;
            const action = control.dataset.roleAction;
            const menu = row.querySelector('.local-role-menu');
            const toggle = menu.querySelector('summary');
            const editor = row.querySelector('[data-role-edit]');
            const nameField = row.querySelector('[data-local-name]');
            menu.open = false;
            if (action === 'edit') {
                editor.hidden = false;
                nameField.focus();
                return;
            }
            if (action === 'cancel') {
                setRoleName(row, role);
                editor.hidden = true;
                toggle.focus();
                return;
            }
            if (action === 'map') {
                if (add.disabled) {
                    toggle.focus();
                    return;
                }
                const source = cognitoRole.value.trim();
                addMapping(role, source);
                cognitoRole.value = '';
                return;
            }
            const name = nameField.value.trim();
            if (action === 'rename' && (!name || name === role)) return;
            if (action === 'delete' && !window.confirm('Delete the local role "' + role + '"?')) {
                toggle.focus();
                return;
            }
            const deleting = action === 'delete';
            const controls = row.querySelectorAll('button, input');
            controls.forEach(element => element.disabled = true);
            status.textContent = '';
            try {
                const { name: saved, nameStillExists } = await requestRole(deleting ? 'DELETE' : 'PATCH', deleting ? { role } : { role, name });
                const replaced = deleting ? null : findLocalRole(saved);
                options().forEach(select => {
                    const option = findOption(select, role);
                    if (deleting) {
                        option?.remove();
                    } else if (option) {
                        if (replaced?.hasAttribute('data-local-only')) findOption(select, saved)?.remove();
                        option.value = option.textContent = saved;
                    }
                    if (nameStillExists && !findOption(select, role)) setMappingOption(select, role, false);
                });
                for (const tag of rows.querySelectorAll('.selected-role')) {
                    const value = tag.querySelector('input');
                    if (value.value !== role) continue;
                    if (deleting) {
                        const picker = tag.closest('[data-role-picker]');
                        tag.remove();
                        picker.querySelector('[data-role-select]').required = !picker.querySelector('.selected-role');
                    } else {
                        value.value = saved;
                        tag.querySelector('span').textContent = saved;
                        tag.querySelector('button').setAttribute('aria-label', 'Remove ' + saved);
                    }
                }
                if (deleting) {
                    row.remove();
                    input.focus();
                } else {
                    if (replaced?.hasAttribute('data-local-only')) replaced.remove();
                    setRoleName(row, saved);
                    editor.hidden = true;
                    toggle.focus();
                }
                if (nameStillExists && !findLocalRole(role)) showRole(role, false);
                status.textContent = deleting ? 'Role deleted: ' + role : 'Role renamed: ' + saved;
                update();
            } catch (error) {
                status.textContent = error.message;
                if (deleting) toggle.focus();
            } finally {
                controls.forEach(element => element.disabled = false);
            }
        });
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
