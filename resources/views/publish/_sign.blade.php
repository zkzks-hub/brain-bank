{{-- The password form that signs a policy proposal or a batch. $action, $label, $id (unique per page). --}}
<form method="post" action="{{ $action }}" class="stack-sm">
    @csrf
    <div class="field">
        <label class="label" for="{{ $id }}">Your password</label>
        <input class="input" type="password" id="{{ $id }}" name="password" required autocomplete="current-password"
               @error('password') aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
        @error('password')
            <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
        <p class="hint">Signing is recorded with your name. Type your password to confirm it is you.</p>
    </div>
    <p><button type="submit" class="btn"><x-icon name="pencil" />{{ $label }}</button></p>
</form>
