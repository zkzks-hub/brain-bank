{{-- Move two-step verification to a new phone, step 2: scan the new key, confirm with a code from the new phone. --}}
@extends('shell')

@section('title', 'Move to a new phone')

@section('content')
<a class="back-link" href="{{ route('account.security') }}"><x-icon name="arrow-left" />Security</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Move to a new phone</h1>
        <p class="muted measure">Your old phone keeps working until you finish here. Finish within {{ $minutes }} minutes, or start again from Security.</p>
    </div>
</div>

@if ($usedRecoveryCode)
    <p @class(['alert', 'alert-warning' => $codesLeft <= 2, 'alert-info' => $codesLeft > 2])>
        <x-icon :name="$codesLeft <= 2 ? 'alert-triangle' : 'info'" />
        <span>You used a recovery code. {{ $codesLeft }} of {{ \App\Auth\RecoveryCodes::COUNT }} are left.@if ($codesLeft <= 2) Make new ones on Security after the move.@endif</span>
    </p>
@endif

<div class="card form-card">
    <ol class="stack-lg setup-steps">
        <li class="stack-sm">
            <h2>1. Add {{ config('app.name') }} to the new phone</h2>
            <p>Open the authenticator app on the new phone, add an account and scan this code.</p>
            <div class="qr">{!! $qr !!}</div>
            <p class="hint">Cannot scan? Choose to enter a setup key and type: <code class="setup-key">{{ $key }}</code> (time-based). On the new phone, <a href="{{ $uri }}">open the app directly</a>.</p>
        </li>
        <li>
            <form class="stack-sm" method="post" action="{{ route('account.two-step.move.finish') }}" novalidate>
                @csrf
                @method('put')
                <h2>2. Enter the code the new phone shows</h2>
                <div class="field">
                    <label class="label" for="code">6-digit code from the new phone</label>
                    <input class="input input-code" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required maxlength="7"
                           @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                    @error('code')
                        <p class="field-error" id="code-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-actions"><button type="submit" class="btn"><x-icon name="shield" />Move to this phone</button></div>
            </form>
        </li>
    </ol>
    <form method="post" action="{{ route('account.two-step.move.cancel') }}" class="form-actions">
        @csrf
        @method('delete')
        <button type="submit" class="btn btn-ghost">Cancel and keep the old phone</button>
    </form>
</div>
@endsection
