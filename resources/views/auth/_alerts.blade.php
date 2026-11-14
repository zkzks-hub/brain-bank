{{-- Status and error lines at the top of a signed-out form. $field: the error key to show (default email). --}}
@php($field ??= 'email')
@if (session('status'))
    <div class="alert alert-success" role="status">
        <x-icon name="check-circle" />
        <p>{{ session('status') }}</p>
    </div>
@endif
@error($field)
    <div class="alert alert-error" id="form-error" role="alert">
        <x-icon name="alert-circle" />
        <p>{{ $message }}</p>
    </div>
@enderror
