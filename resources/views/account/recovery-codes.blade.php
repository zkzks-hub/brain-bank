{{-- The recovery codes, shown once right after they are made. --}}
@extends('shell')

@section('title', 'Recovery codes')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Keep your recovery codes</h1>
        <p class="muted measure">If you lose your phone, each code signs you in once in place of the app code. They are shown only now.</p>
    </div>
</div>

<div class="card form-card">
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>Save them in your password manager or print them, and keep them away from your phone.</span></p>
    <ul class="recovery-codes" aria-label="Recovery codes">
        @foreach ($codes as $code)
            <li><code>{{ $code }}</code></li>
        @endforeach
    </ul>
    <div class="form-actions">
        <a class="btn" href="{{ route('account.security') }}"><x-icon name="check" />I have saved them</a>
    </div>
</div>
@endsection
