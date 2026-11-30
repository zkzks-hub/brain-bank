{{-- Platform: one company with its current contract, contract history, people and recent activity. --}}
@extends('shell')

@section('title', $company->name)

@section('content')
@php([$state, $contract] = $standing)
<a class="back-link" href="{{ route('platform.companies') }}"><x-icon name="arrow-left" />Companies</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $company->name }}</h1>
        <div class="cluster">
            <x-contract-state :state="$state" :days="$contract?->daysLeft($today)" />
            <span class="muted">Short name: {{ $company->slug }}</span>
        </div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="{{ route('platform.companies.edit', $company) }}"><x-icon name="pencil" />Edit</a>
        <form method="post" action="{{ route('workspace.switch') }}">
            @csrf
            <button type="submit" class="btn btn-secondary" name="company" value="{{ $company->id }}"><x-icon name="arrow-right" />Open workspace</button>
        </form>
        <a class="btn" href="{{ route('platform.contracts.create', $company) }}"><x-icon name="plus" />New contract</a>
    </div>
</div>

@if ($sent = session('invitation_link'))
    <section class="card stack" aria-labelledby="invite-link">
        <h2 id="invite-link">Invitation link for {{ $sent['email'] }}</h2>
        @if ($sent['mailed'])
            <p>The invitation email is on its way and usually arrives within a few minutes. If it does not arrive, send this link yourself.</p>
        @else
            <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>The email was not sent</strong> (mail is not set up on the server, or it could not be queued). Send this link to the person yourself.</span></p>
        @endif
        <div class="field">
            <label class="label" for="invite-link-value">Link (works once, for 72 hours)</label>
            <input class="input" id="invite-link-value" type="text" value="{{ $sent['link'] }}" readonly>
            <p class="hint">Shown only now. Sending the invitation again makes a new link.</p>
        </div>
    </section>
@endif

@unless (in_array($state, ['active', 'ending'], true))
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>No access today.</strong> People in this company see a "paused" page until a contract is active and its dates cover the day. Their data is kept.</span></p>
@endunless

<div class="company-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="current">
            <h2 id="current">{{ in_array($state, ['active', 'ending'], true) ? 'Current contract' : 'Latest contract' }}</h2>
            @if ($contract)
                <dl class="details">
                    <div><dt>Plan</dt><dd>{{ $contract->plan }}</dd></div>
                    <div><dt>Starts on</dt><dd>{{ $contract->starts_on->format('j M Y') }}</dd></div>
                    <div><dt>Ends on</dt><dd>{{ $contract->ends_on?->format('j M Y') ?? 'No end date' }}</dd></div>
                    @if (in_array($state, ['active', 'ending'], true) && $contract->ends_on)
                        <div><dt>Days left</dt><dd>{{ $contract->daysLeft($today) }}</dd></div>
                    @endif
                    <div><dt>Reference</dt><dd>{{ $contract->contract_ref ?? '—' }}</dd></div>
                    <div><dt>Margin</dt><dd>{{ $contract->margin_percent !== null ? \App\Billing\Pricing::label((float) $contract->margin_percent) : 'Platform default ('.\App\Billing\Pricing::label(\App\Billing\Pricing::platformMargin()).')' }} · <a href="{{ route('platform.billing.show', $company) }}">Billing</a></dd></div>
                    <div><dt>Source</dt><dd>Offline</dd></div>
                </dl>
                @if ($contract->notes)
                    <p class="hint">{{ $contract->notes }}</p>
                @endif
            @else
                <p class="muted">No contract yet.</p>
            @endif
        </section>

        <section class="stack" aria-labelledby="contracts">
            <h2 id="contracts">All contracts</h2>
            @if ($company->subscriptions->isEmpty())
                <p class="muted">None yet.</p>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">Plan</th>
                                <th scope="col">Period</th>
                                <th scope="col">State</th>
                                <th scope="col">Reference</th>
                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($company->subscriptions as $row)
                                <tr>
                                    <td>{{ $row->plan }}</td>
                                    <td class="nowrap">{{ $row->starts_on->format('j M Y') }} – {{ $row->ends_on?->format('j M Y') ?? 'no end date' }}</td>
                                    <td><x-contract-state :state="$row->state($today)" :days="$row->daysLeft($today)" /></td>
                                    <td>{{ $row->contract_ref ?? '—' }}</td>
                                    <td class="num"><a class="btn btn-sm btn-ghost" href="{{ route('platform.contracts.edit', [$company, $row]) }}"><x-icon name="pencil" />Edit<span class="visually-hidden"> the {{ $row->plan }} contract from {{ $row->starts_on->format('j M Y') }}</span></a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="card stack" aria-labelledby="ai-consent">
            <h2 id="ai-consent">AI and internal knowledge</h2>
            <p class="muted">The company decides which AI providers may receive its internal facts and staff input. Record its choice here. A provider also needs its own switch on.</p>
            @if ($aiProviders->isEmpty())
                <p class="muted">No AI providers are in use yet.</p>
            @else
                <form class="stack" method="post" action="{{ route('platform.companies.ai-consent', $company) }}">
                    @csrf
                    @method('put')
                    <div class="choice-list">
                        @foreach ($aiProviders as $provider)
                            <label class="choice">
                                <input type="checkbox" name="providers[]" value="{{ $provider->id }}" @checked(in_array($provider->id, $aiConsents, true))>
                                <span class="row-main">
                                    <span class="row-title">{{ $provider->name }}</span>
                                    <span class="row-meta">{{ $provider->internal_knowledge ? 'Its switch allows internal knowledge.' : 'Its own switch is off, so it gets none until that is on too.' }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-secondary">Save choices</button>
                    </div>
                </form>
            @endif
        </section>

        <section class="card stack" aria-labelledby="trusted-browsers">
            <div class="card-head">
                <h2 id="trusted-browsers">Trusted browsers</h2>
                <span @class(['chip', 'chip-success' => $company->trusted_browsers])>{{ $company->trusted_browsers ? 'Allowed' : 'Off' }}</span>
            </div>
            <p class="muted">Whether this company's people may trust a browser after the two-step code, so it signs them in by itself for up to {{ $trustDays }} {{ \Illuminate\Support\Str::plural('day', $trustDays) }} (the platform limit). Record the company's choice. Turning it off forgets their trusted browsers at once.</p>
            <form class="stack" method="post" action="{{ route('platform.companies.trusted-browsers', $company) }}">
                @csrf
                @method('put')
                <div class="choice-list">
                    <input type="hidden" name="allowed" value="0">
                    <label class="choice">
                        <input type="checkbox" name="allowed" value="1" @checked($company->trusted_browsers)>
                        <span class="row-main"><span class="row-title">People may trust their browsers</span><span class="row-meta">Someone in several companies can trust a browser only if every one of them allows it.</span></span>
                    </label>
                </div>
                <div class="form-actions"><button type="submit" class="btn btn-secondary">Save</button></div>
            </form>
        </section>

        <section class="card stack" aria-labelledby="site">
            <div class="card-head">
                <h2 id="site">Site connection</h2>
                <a class="btn btn-sm btn-ghost" href="{{ route('platform.companies.site', $company) }}"><x-icon name="plug" />Open</a>
            </div>
            <p class="muted">
                @switch($connector?->state() ?? 'off')
                    @case('connected')
                        Connected. Last contact {{ $connector->last_contact_at->format('j M Y, H:i') }} UTC.
                        @break
                    @case('waiting')
                        Switched on. Waiting for the first call from the site.
                        @break
                    @default
                        Off. Make a secret and switch it on so the site can send its catalog.
                @endswitch
            </p>
            @if ($lastExport)
                <p class="row-meta">Latest export: {{ $lastExport->family_name }}, {{ number_format($lastExport->items_received) }} products, {{ strtolower(\App\Models\CatalogExport::STATUSES[$lastExport->status]) }}.</p>
            @endif
        </section>

        <section class="card stack" aria-labelledby="families">
            <div class="card-head">
                <h2 id="families">Product families</h2>
                <a class="btn btn-sm btn-ghost" href="{{ route('platform.companies.families', $company) }}"><x-icon name="drawers" />Open</a>
            </div>
            <p class="muted">
                @if ((int) $families->total === 0)
                    None yet. Families appear when the site sends them.
                @else
                    {{ (int) $families->total }} {{ (int) $families->total === 1 ? 'family' : 'families' }}, {{ (int) $families->checked }} with a current defect report{{ (int) $families->checked ? ': '.number_format((int) $families->defects).' defects' : '' }}.
                @endif
            </p>
        </section>
    </div>

    <div class="stack-lg">
        <section class="card stack" aria-labelledby="people">
            <div class="card-head">
                <h2 id="people">People <span class="muted">{{ $peopleCount }}</span></h2>
                <span class="cluster">
                    <form method="post" action="{{ route('workspace.switch') }}">
                        @csrf
                        <input type="hidden" name="next" value="/people">
                        <button type="submit" class="btn btn-sm btn-ghost" name="company" value="{{ $company->id }}"><x-icon name="users" />Manage</button>
                    </form>
                    <a class="btn btn-sm btn-secondary" href="{{ route('platform.invitations.create', $company) }}"><x-icon name="plus" />Invite</a>
                </span>
            </div>
            @if ($people->isEmpty())
                <p class="muted">No people in this company yet.</p>
            @else
                <ul class="list">
                    @foreach ($people as $membership)
                        <li class="row">
                            <span class="row-main">
                                <span class="row-title">{{ $membership->user->name }}</span>
                                <span class="row-meta">{{ $membership->user->email }}</span>
                            </span>
                            <span class="cluster">
                                <span class="chip">{{ $membership->levelLabel() }}@if ($membership->department) · {{ $membership->department->name }}@endif</span>
                                @if ($membership->status !== 'active')
                                    <span class="chip chip-danger"><x-icon name="pause" />Disabled</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($invitations->isNotEmpty())
            <section class="card stack" aria-labelledby="invitations">
                <h2 id="invitations">Invitations waiting <span class="muted">{{ $invitations->count() }}</span></h2>
                <ul class="list">
                    @foreach ($invitations as $invitation)
                        <li class="stack-sm">
                            <span class="row">
                                <span class="row-main">
                                    <span class="row-title">{{ $invitation->name }}</span>
                                    <span class="row-meta">{{ $invitation->email }}</span>
                                </span>
                                <span class="chip">{{ \App\Models\Membership::LEVELS[$invitation->level] ?? $invitation->level }}</span>
                            </span>
                            <span class="cluster">
                                @if ($invitation->expires_at->isPast())
                                    <span class="chip chip-warning"><x-icon name="clock" />Expired</span>
                                @else
                                    <span class="row-meta">Link works until {{ $invitation->expires_at->format('j M, H:i') }} UTC</span>
                                @endif
                                <form method="post" action="{{ route('platform.invitations.resend', [$company, $invitation]) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="mail" />Send again<span class="visually-hidden"> to {{ $invitation->email }}</span></button>
                                </form>
                                <form method="post" action="{{ route('platform.invitations.destroy', [$company, $invitation]) }}">
                                    @csrf
                                    @method('delete')
                                    <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="x" />Cancel<span class="visually-hidden"> the invitation for {{ $invitation->email }}</span></button>
                                </form>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="card stack" aria-labelledby="activity">
            <h2 id="activity">Recent activity</h2>
            @if ($activity->isEmpty())
                <p class="muted">Nothing recorded yet.</p>
            @else
                <ul class="list">
                    @foreach ($activity as $entry)
                        <li><x-activity-entry :entry="$entry" /></li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</div>
@endsection
