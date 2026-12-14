<fieldset data-mapping-row class="mapping-row">
    <legend>Mapping {{ $number }}</legend>
    <div class="local-role-heading">
        <div class="mapping-summary">
            <strong data-mapping-label>{{ $source }}</strong>
            <span data-mapping-targets></span>
        </div>
        <details class="local-role-menu">
            <summary data-mapping-menu aria-label="Actions for mapping {{ $number }}"><span aria-hidden="true">⋯</span></summary>
            <div class="local-role-menu-items">
                <button type="button" data-edit-mapping>Edit mapping</button>
                <button type="button" data-remove-mapping>Remove mapping</button>
            </div>
        </details>
    </div>
    <div class="mapping-fields" data-mapping-fields hidden>
        <p><label for="mapping-source-{{ $index }}">Cognito role</label><br>
            <input id="mapping-source-{{ $index }}" name="mappings[{{ $index }}][source]" value="{{ $source }}" placeholder="e.g. course_editor" maxlength="128" required>
        </p>
        <div data-role-picker>
            <label for="mapping-targets-{{ $index }}">Roles in {{ config('app.name') }}</label>
            <select id="mapping-targets-{{ $index }}" data-role-select>
                <option value="">Select a role to add</option>
                @foreach ($roles as $role)
                    <option value="{{ $role }}" @disabled(in_array($role, (array) $targets, true))>{{ $role }}</option>
                @endforeach
                @foreach ($localOnlyRoles as $role)
                    <option value="{{ $role }}" disabled>{{ $role }} (local only)</option>
                @endforeach
            </select>
            <div class="selected-roles" data-selected-roles="mappings[{{ $index }}][targets][]" aria-live="polite">
                @foreach ($roles as $role)
                    @continue(! in_array($role, (array) $targets, true))
                    <span class="selected-role">
                        <input type="hidden" name="mappings[{{ $index }}][targets][]" value="{{ $role }}">
                        <span>{{ $role }}</span>
                        <button type="button" data-remove-role aria-label="Remove {{ $role }}">×</button>
                    </span>
                @endforeach
            </div>
        </div>
        <button class="quiet" type="button" data-done-mapping>Done editing</button>
    </div>
    <p>
        <input type="hidden" name="mappings[{{ $index }}][sync_to_cognito]" value="0">
        <label><input type="checkbox" name="mappings[{{ $index }}][sync_to_cognito]" value="1" @checked(in_array($syncToCognito, [true, 1, '1'], true))> Sync this role to Cognito</label>
    </p>
</fieldset>
