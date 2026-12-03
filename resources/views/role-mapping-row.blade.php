<fieldset data-mapping-row class="mapping-row">
    <legend>Mapping {{ $number }}</legend>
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
    <button class="quiet" type="button" data-remove-mapping aria-label="Remove mapping {{ $number }}">Remove mapping</button>
</fieldset>
