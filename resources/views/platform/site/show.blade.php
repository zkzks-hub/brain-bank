{{-- Platform: a company's site connection (connector id, secret, switch) and the catalog exports its site pushed. Super Admin only. --}}
@extends('shell')

@section('title', 'Site connection · '.$company->name)

@section('content')
@php
    $state = $connector?->state() ?? 'off';
    $refusals = [
        'unknown_connector' => 'unknown connector id', 'connector_off' => 'the connection is switched off', 'no_secret' => 'no readable secret',
        'bad_headers' => 'headers missing or malformed', 'clock' => "the site's clock is more than five minutes off",
        'too_large' => 'the request was too large', 'signature' => 'the signature did not match the secret',
        'replayed' => 'a request id was used twice', 'paused' => 'no contract covers today',
    ];
@endphp
<a class="back-link" href="{{ route('platform.companies.show', $company) }}"><x-icon name="arrow-left" />{{ $company->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Site connection</h1>
        <p class="muted measure">The company's website sends its catalog here, one family at a time. The site always starts the call and signs each request with the secret below. Nothing on the site changes from this screen.</p>
    </div>
    <div class="page-head-actions">
        @if ($state === 'connected')
            <span class="chip chip-success"><x-icon name="check-circle" />Connected</span>
        @elseif ($state === 'waiting')
            <span class="chip chip-warning"><x-icon name="clock" />Waiting for the site</span>
        @else
            <span class="chip"><x-icon name="pause" />Off</span>
        @endif
    </div>
</div>

@if ($secret = session('connector_secret'))
    <section class="card stack" aria-labelledby="new-secret">
        <h2 id="new-secret">Enter these in the connector on the site</h2>
        <div class="field">
            <label class="label" for="new-endpoint">Brain Bank address</label>
            <input class="input" id="new-endpoint" type="text" value="{{ $endpoint }}" readonly>
        </div>
        <div class="field">
            <label class="label" for="new-id">Connector id</label>
            <input class="input" id="new-id" type="text" value="{{ $connector->public_id }}" readonly>
        </div>
        <div class="field">
            <label class="label" for="new-secret-value">Secret</label>
            <input class="input" id="new-secret-value" type="text" value="{{ $secret }}" readonly autocomplete="off" spellcheck="false">
            <p class="hint">Shown only now. It is stored encrypted and never shown again. If it is lost, make a new one.</p>
        </div>
    </section>
@endif

<div class="company-grid">
    <section class="card stack" aria-labelledby="connection">
        <h2 id="connection">Connection</h2>
        <dl class="details">
            <div><dt>Brain Bank address</dt><dd>{{ $endpoint }}</dd></div>
            <div><dt>Connector id</dt><dd>{{ $connector?->public_id ?? 'Made with the first secret' }}</dd></div>
            <div><dt>Secret</dt><dd>
                @if ($connector?->hasSecret())
                    Ending in {{ $connector->secret_hint }}, made {{ $connector->secret_set_at->format('j M Y, H:i') }} UTC
                @else
                    None yet
                @endif
            </dd></div>
            <div><dt>Last contact</dt><dd>{{ $connector?->last_contact_at ? $connector->last_contact_at->format('j M Y, H:i').' UTC' : 'Never' }}@if ($connector?->last_contact_ip) · {{ $connector->last_contact_ip }}@endif</dd></div>
            @if ($connector?->last_refused_at)
                <div><dt>Last refused</dt><dd>{{ $connector->last_refused_at->format('j M Y, H:i') }} UTC: {{ $refusals[$connector->last_refused_reason] ?? $connector->last_refused_reason }}</dd></div>
            @endif
        </dl>
        <form method="post" action="{{ route('platform.companies.site.secret', $company) }}">
            @csrf
            <button type="submit" class="btn btn-secondary"><x-icon name="lock" />{{ $connector?->hasSecret() ? 'Make a new secret' : 'Make the secret' }}</button>
            @if ($connector?->hasSecret())
                <p class="hint">The old secret stops working at once. Enter the new one on the site straight after.</p>
            @endif
        </form>
    </section>

    <section class="card stack" aria-labelledby="settings">
        <h2 id="settings">Settings</h2>
        <form class="stack" method="post" action="{{ route('platform.companies.site.update', $company) }}">
            @csrf
            @method('put')
            <x-field name="site_url" label="Site address" :value="$connector?->site_url" maxlength="255" inputmode="url" autocomplete="off"
                hint="For reference, for example the local copy of the site. Requests are accepted from any address that signs them correctly." />
            <div class="choice-list">
                <input type="hidden" name="active" value="0">
                <label class="choice">
                    <input type="checkbox" name="active" value="1" @checked(old('active', $connector?->active ?? false))>
                    <span class="row-main"><span class="row-title">Accept requests from the site</span><span class="row-meta">Off refuses every request, even a correctly signed one. Exports already received are kept.</span></span>
                </label>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-secondary">Save</button>
            </div>
        </form>
    </section>
</div>

<section class="stack" aria-labelledby="exports">
    <div class="card-head">
        <h2 id="exports">Exports received</h2>
        <a class="btn btn-sm btn-ghost" href="{{ route('platform.companies.families', $company) }}"><x-icon name="drawers" />Product families</a>
    </div>
    @if ($exports->isEmpty())
        <div class="card empty stack">
            <p class="muted">None yet. When the site sends a family, it appears here with each product it contained.</p>
        </div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Family</th>
                        <th scope="col">State</th>
                        <th scope="col" class="num">Products</th>
                        <th scope="col">Started</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($exports as $export)
                        <tr>
                            <td><a href="{{ route('platform.companies.site.export', [$company, $export->id]) }}">{{ $export->family_name }}</a>@if ($export->site_user)<span class="row-meta"> · {{ $export->site_user }}</span>@endif</td>
                            <td>@include('platform.site._state', ['export' => $export])</td>
                            <td class="num nowrap">{{ number_format($export->items_received) }}@if ($export->items_received !== $export->items_expected) / {{ number_format($export->items_expected) }}@endif</td>
                            <td class="nowrap">{{ $export->created_at->format('j M Y, H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('pagination', ['paginator' => $exports])
    @endif
</section>
@endsection
