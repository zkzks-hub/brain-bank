{{-- Your own account: two-step verification, password, open sessions (system plan 6.1, Security). --}}
@extends('shell')

@section('title', 'Security')

@section('content')
@php($passwordErrors = $errors->getBag('password'))
<div class="page-head">
    <div class="stack-sm">
        <h1>Security</h1>
        <p class="muted">Two-step verification, your password, and the places you are signed in.</p>
    </div>
</div>

<div class="company-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="two-step">
            <div class="card-head">
                <h2 id="two-step">Two-step verification</h2>
                @if ($user->hasTwoStep())
                    <span class="chip chip-success"><x-icon name="shield" />On</span>
                @else
                    <span class="chip chip-warning">Off</span>
                @endif
            </div>

            @if ($user->hasTwoStep())
                <p>Each sign-in asks for a code from your authenticator app. On since {{ $user->two_factor_confirmed_at->format('j M Y') }}.</p>
                <p @class(['alert', 'alert-warning' => $codesLeft <= 2, 'alert-info' => $codesLeft > 2])>
                    <x-icon :name="$codesLeft <= 2 ? 'alert-triangle' : 'info'" />
                    <span>{{ $codesLeft }} of {{ \App\Auth\RecoveryCodes::COUNT }} recovery codes left. Each one signs you in once if you lose your phone.</span>
                </p>

                <form class="stack-sm security-block" method="post" action="{{ route('account.recovery-codes.replace') }}" novalidate>
                    @csrf
                    <h3>New recovery codes</h3>
                    <p class="hint">Makes eight new codes. The old ones stop working.</p>
                    <div class="field">
                        <label class="label" for="codes-password">Your password</label>
                        <input class="input" id="codes-password" name="password" type="password" autocomplete="current-password" required maxlength="1024"
                               @if ($errors->codes->has('password')) aria-invalid="true" aria-describedby="codes-password-error" @endif>
                        @if ($errors->codes->has('password'))
                            <p class="field-error" id="codes-password-error"><x-icon name="alert-circle" />{{ $errors->codes->first('password') }}</p>
                        @endif
                    </div>
                    <div class="form-actions"><button type="submit" class="btn btn-secondary">Make new codes</button></div>
                </form>

                <form class="stack-sm security-block" method="post" action="{{ route('account.two-step.move.start') }}" novalidate>
                    @csrf
                    <h3 id="move-phone">Move to a new phone</h3>
                    <p class="hint">For a new phone or a new authenticator app. Prove it is you with your password and a code from the old phone, or a recovery code if the old phone is gone. Then you scan a new code with the new phone. Every trusted browser is forgotten.</p>
                    <div class="field">
                        <label class="label" for="move-password">Your password</label>
                        <input class="input" id="move-password" name="password" type="password" autocomplete="current-password" required maxlength="1024"
                               @if ($errors->move->has('password')) aria-invalid="true" aria-describedby="move-password-error" @endif>
                        @if ($errors->move->has('password'))
                            <p class="field-error" id="move-password-error"><x-icon name="alert-circle" />{{ $errors->move->first('password') }}</p>
                        @endif
                    </div>
                    <div class="field">
                        <label class="label" for="move-code">Code from the old phone, or a recovery code</label>
                        <input class="input" id="move-code" name="code" type="text" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required maxlength="64"
                               @if ($errors->move->has('code')) aria-invalid="true" aria-describedby="move-code-error" @endif>
                        @if ($errors->move->has('code'))
                            <p class="field-error" id="move-code-error"><x-icon name="alert-circle" />{{ $errors->move->first('code') }}</p>
                        @endif
                    </div>
                    <div class="form-actions"><button type="submit" class="btn btn-secondary"><x-icon name="phone" />Continue to the new phone</button></div>
                </form>

                @unless ($user->requiresTwoStep())
                    <form class="stack-sm security-block" method="post" action="{{ route('account.two-step.destroy') }}" novalidate>
                        @csrf
                        @method('delete')
                        <h3>Turn off</h3>
                        <div class="field">
                            <label class="label" for="off-password">Your password</label>
                            <input class="input" id="off-password" name="password" type="password" autocomplete="current-password" required maxlength="1024"
                                   @if ($errors->off->has('password')) aria-invalid="true" aria-describedby="off-password-error" @endif>
                            @if ($errors->off->has('password'))
                                <p class="field-error" id="off-password-error"><x-icon name="alert-circle" />{{ $errors->off->first('password') }}</p>
                            @endif
                        </div>
                        <div class="form-actions"><button type="submit" class="btn btn-ghost">Turn off two-step verification</button></div>
                    </form>
                @endunless
            @else
                @if ($user->requiresTwoStep())
                    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>Your account must use two-step verification.</span></p>
                @endif
                <p>Protect your account with a code from an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password and others) as well as your password.</p>
                <div class="form-actions"><a class="btn" href="{{ route('account.two-step') }}"><x-icon name="shield" />Set up two-step verification</a></div>
            @endif
        </section>

        <form class="card stack" method="post" action="{{ route('account.password') }}" novalidate aria-labelledby="password-title">
            @csrf
            @method('put')
            <h2 id="password-title">Change password</h2>
            <div class="field">
                <label class="label" for="current-password">Current password</label>
                <input class="input" id="current-password" name="current_password" type="password" autocomplete="current-password" required maxlength="1024"
                       @if ($passwordErrors->has('current_password')) aria-invalid="true" aria-describedby="current-password-error" @endif>
                @if ($passwordErrors->has('current_password'))
                    <p class="field-error" id="current-password-error"><x-icon name="alert-circle" />{{ $passwordErrors->first('current_password') }}</p>
                @endif
            </div>
            @include('auth._new-password', ['bag' => 'password', 'prefix' => 'new-'])
            <p class="hint">Your other sessions are signed out when you save.</p>
            <div class="form-actions"><button type="submit" class="btn">Change password</button></div>
        </form>
    </div>

    <section class="card stack" aria-labelledby="sessions">
        <div class="card-head">
            <h2 id="sessions">Where you are signed in</h2>
            <span class="muted">{{ $sessions->count() }}</span>
        </div>
        @if ($trustedSession)
            <p class="hint">This browser is trusted, so this session lasts until {{ $trustedSession->expires_at->format('j M Y, H:i') }} UTC. Others end {{ $sessionHours >= 48 ? intdiv($sessionHours, 24).' days' : $sessionHours.' hours' }} after sign-in.</p>
        @else
            <p class="hint">A session ends {{ $sessionHours >= 48 ? intdiv($sessionHours, 24).' days' : $sessionHours.' hours' }} after sign-in. This one started {{ $signedInAt->format('j M Y, H:i') }} UTC.</p>
        @endif
        @if ($sessions->isEmpty())
            <p class="muted">Sessions are listed when they are kept in the database.</p>
        @else
            <ul class="list">
                @foreach ($sessions as $session)
                    <li class="row">
                        <span class="cluster">
                            <x-icon :name="str_contains($session->device, 'iPhone') || str_contains($session->device, 'Android') ? 'phone' : 'device'" />
                            <span class="row-main">
                                <span class="row-title">{{ $session->device }}@if ($session->current) <span class="chip chip-success">This device</span>@endif</span>
                                <span class="row-meta">{{ $session->ip ?? 'Unknown address' }} · {{ $session->last_active->gt(now()->subMinute()) ? 'active now' : 'active '.$session->last_active->diffForHumans() }}</span>
                            </span>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
        <form method="post" action="{{ route('account.sessions.end') }}">
            @csrf
            <button type="submit" class="btn btn-secondary"><x-icon name="sign-out" />Sign out everywhere else</button>
        </form>

        <div class="stack-sm security-block">
            <div class="card-head">
                <h3 id="trusted-browsers">Trusted browsers</h3>
                <span class="muted">{{ $trusted->count() }}</span>
            </div>
            <p class="hint">
                @if ($trustDays)
                    A trusted browser signs you in by itself, without your password or a code, for {{ $trustDays }} {{ \Illuminate\Support\Str::plural('day', $trustDays) }}. To trust one, tick "Trust this browser" after the code when you sign in.
                @elseif (! $user->hasTwoStep())
                    Turn on two-step verification to trust a browser.
                @else
                    Trusting browsers is turned off for your account.
                @endif
                Signing out on a browser, or changing your password, stops trusting it. <strong>Sign out everywhere else</strong> forgets all but this one.
            </p>
            @if ($trusted->isNotEmpty())
                <ul class="list" aria-labelledby="trusted-browsers">
                    @foreach ($trusted as $browser)
                        <li class="row row-with-action">
                            <span class="cluster">
                                <x-icon :name="str_contains($browser->label, 'iPhone') || str_contains($browser->label, 'Android') ? 'phone' : 'device'" />
                                <span class="row-main">
                                    <span class="row-title">{{ $browser->label }}@if ($browser->id === $thisBrowser) <span class="chip chip-success">This browser</span>@endif</span>
                                    <span class="row-meta">Trusted until {{ $browser->expires_at->format('j M Y') }} · {{ ! $browser->last_used_at ? 'not used yet' : ($browser->last_used_at->gt(now()->subMinute()) ? 'used just now' : 'last used '.$browser->last_used_at->diffForHumans()) }}{{ $browser->last_ip ? ' from '.$browser->last_ip : '' }}</span>
                                </span>
                            </span>
                            <form method="post" action="{{ route('account.trusted-browsers.forget', $browser->id) }}">
                                @csrf
                                @method('delete')
                                <button type="submit" class="btn btn-sm btn-ghost" aria-label="Forget {{ $browser->label }}{{ $browser->id === $thisBrowser ? ' (this browser)' : '' }}, trusted until {{ $browser->expires_at->format('j M Y') }}">Forget</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
                <form method="post" action="{{ route('account.trusted-browsers.forget-all') }}">
                    @csrf
                    @method('delete')
                    <button type="submit" class="btn btn-secondary"><x-icon name="shield" />Forget all browsers</button>
                </form>
            @endif
        </div>
    </section>
</div>
@endsection
