{{-- The policy table (S9 part 1; architecture doc section 8; docs/PUBLISHING.md): the signed version, a proposal and its signature, and earlier versions. --}}
@extends('shell')

@section('title', 'Policy table')

@section('content')
@php
    $kinds = \App\Models\Statement::KINDS;
    $rule = fn ($rules, $kind) => ($rules[$kind] ?? 'internal') === 'public';
@endphp
<div class="page-head">
    <div class="stack-sm">
        <a class="back-link" href="{{ route('publish') }}"><x-icon name="arrow-left" />Publish</a>
        <h1>Policy table</h1>
        <p class="muted measure">Which kinds of fact {{ $company->name }} lets customers see. It is the company's own rule: a person of the company who signs publish batches signs it, and every change is a new version. The policy only allows: each fact still needs a person's approval, a person who makes it public, and a signed publish batch.</p>
    </div>
</div>

@include('publish._subnav', ['here' => 'policy'])

@if ($errors->has('rules'))
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('rules') }}</span></div>
@endif

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="signed">
            <h2 id="signed">Signed policy</h2>
            @if ($policy)
                <p class="muted">Version {{ $policy->version }}, signed by {{ $people[$policy->signed_by] ?? 'a former member' }} on <time datetime="{{ $policy->signed_at?->toIso8601String() }}">{{ $policy->signed_at?->format('j M Y') }}</time>.</p>
            @else
                <p class="muted">No version is signed yet, so nothing can be made public or published.</p>
            @endif
            <div class="table-wrap" tabindex="0" role="region" aria-label="The policy table">
                <table class="table">
                    <caption class="visually-hidden">What each kind of knowledge may be</caption>
                    <thead>
                        <tr>
                            <th scope="col">Knowledge</th>
                            <th scope="col">What it holds</th>
                            <th scope="col">Rule</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($kinds as $kind => $label)
                            <tr>
                                <th scope="row">{{ $label }} facts</th>
                                <td>{{ \App\Publishing\Policy::HINTS[$kind] ?? '' }}</td>
                                <td>
                                    @if (! $policy)
                                        <span class="chip"><x-icon name="clock" />Not signed</span>
                                    @elseif ($rule($policy->rules, $kind))
                                        <span class="chip chip-success"><x-icon name="globe" />May be public</span>
                                    @else
                                        <span class="chip chip-brass"><x-icon name="lock" />Internal only</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        @foreach (\App\Publishing\Policy::ALWAYS_INTERNAL as $what)
                            <tr>
                                <th scope="row">{{ $what }}</th>
                                <td>Selection knowledge and your team's own words.</td>
                                <td><span class="chip chip-brass"><x-icon name="lock" />Always internal</span></td>
                            </tr>
                        @endforeach
                        <tr>
                            <th scope="row">Not collected</th>
                            <td>{{ \App\Publishing\Policy::NOT_COLLECTED }}</td>
                            <td><span class="chip"><x-icon name="x" />Never stored</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        @if ($versions->count() > 1)
            <section class="card stack" aria-labelledby="versions">
                <h2 id="versions">Earlier versions</h2>
                <ul class="list">
                    @foreach ($versions->where('status', 'replaced') as $version)
                        <li class="row">
                            <div class="stack-sm">
                                <span class="row-title">Version {{ $version->version }}</span>
                                <span class="row-meta">Signed by {{ $people[$version->signed_by] ?? 'a former member' }} on {{ $version->signed_at?->format('j M Y') }} · public: {{ implode(', ', array_map(fn ($k) => $kinds[$k] ?? $k, $version->publicKinds())) ?: 'nothing' }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>

    <section class="card stack" aria-labelledby="proposal">
        <h2 id="proposal">{{ $proposal ? 'Proposal: version '.$proposal->version : 'Propose a change' }}</h2>
        @if ($proposal)
            <p class="alert alert-warning"><x-icon name="clock" /><span>Waits for a signature. Proposed by {{ $people[$proposal->proposed_by] ?? 'someone' }} on {{ $proposal->updated_at->format('j M Y') }}.</span></p>
        @endif
        @if ($canPropose)
            <form method="post" action="{{ route('publish.policy.propose') }}" class="stack">
                @csrf
                @foreach ($kinds as $kind => $label)
                    <fieldset class="choice-list">
                        <legend class="label">{{ $label }} facts</legend>
                        @foreach (\App\Publishing\Policy::RULES as $value => $text)
                            <label class="choice choice-compact">
                                <input type="radio" name="rules[{{ $kind }}]" value="{{ $value }}" @checked(($form[$kind] ?? 'internal') === $value)>
                                <span class="row-title">{{ $text }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                @endforeach
                <p class="hint">Turning a kind internal takes its facts out of the public copy as soon as the version is signed. Turning one public lets people with "Make a fact public" (K3) make its approved facts public; they still go out only with a signed batch.</p>
                <p><button type="submit" class="btn btn-secondary"><x-icon name="check" />{{ $proposal ? 'Save the proposal' : 'Propose' }}</button></p>
            </form>
        @elseif (! $proposal)
            <p class="muted">Proposing a change needs the switch "Prepare publish batches" (K4) or "Sign publish batches" (K5).</p>
        @endif

        @if ($proposal && $canSign)
            <h3>Sign version {{ $proposal->version }}</h3>
            <p class="muted">You sign what the proposal says now.</p>
            @include('publish._sign', ['action' => route('publish.policy.sign', $proposal->id), 'label' => 'Sign the policy', 'id' => 'policy-password'])
        @elseif ($proposal)
            <p class="muted">A person of the company with the switch "Sign publish batches" (K5) signs it. They are told on the bell.</p>
        @endif
        @if ($proposal && $canPropose)
            <form method="post" action="{{ route('publish.policy.discard', $proposal->id) }}">
                @csrf
                <button type="submit" class="btn btn-ghost"><x-icon name="x" />Discard the proposal</button>
            </form>
        @endif
    </section>
</div>
@endsection
