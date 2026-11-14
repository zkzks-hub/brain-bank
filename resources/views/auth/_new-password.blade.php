{{-- New password and its repeat, for invitations, reset links and the security page. --}}
@php($bag = $errors->getBag($bag ?? 'default'))
@php($prefix ??= '')
<div class="field">
    <label class="label" for="{{ $prefix }}password">{{ $label ?? 'New password' }}</label>
    <input class="input" id="{{ $prefix }}password" name="password" type="password" autocomplete="new-password" required
           minlength="{{ \App\Http\Controllers\AccountRules::PASSWORD_MIN }}" maxlength="200"
           aria-describedby="{{ $prefix }}password-hint @if ($bag->has('password')) {{ $prefix }}password-error @endif" @if ($bag->has('password')) aria-invalid="true" @endif>
    <p class="hint" id="{{ $prefix }}password-hint">{{ \App\Http\Controllers\AccountRules::PASSWORD_MIN }} characters or more. A few unrelated words work well, and a password manager is welcome.</p>
    @if ($bag->has('password'))
        <p class="field-error" id="{{ $prefix }}password-error"><x-icon name="alert-circle" />{{ $bag->first('password') }}</p>
    @endif
</div>
<div class="field">
    <label class="label" for="{{ $prefix }}password-confirmation">Same password again</label>
    <input class="input" id="{{ $prefix }}password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" required maxlength="200">
</div>
