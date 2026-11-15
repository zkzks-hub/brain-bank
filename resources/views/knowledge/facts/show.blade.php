{{-- Knowledge desk: one fact with its sources, quotes, decisions, visibility and full history (S6, plan A8; docs/KNOWLEDGE.md "Knowledge desk"). --}}
@extends('shell')

@section('title', $fact->attribute.' · Facts')

@section('content')
@php
    $statusChips = ['draft' => '', 'approved' => 'chip-success', 'corrected' => 'chip-info', 'rejected' => 'chip-danger', 'changed' => 'chip-warning'];
    $agreementChips = ['conflict' => 'chip-danger', 'agree' => 'chip-success', 'single' => '', 'none' => 'chip-warning'];
    $who = fn ($user) => $user ? $user->name.($user->is_super_admin ? ' (Super Admin)' : '') : 'Brain Bank';
    $settled = in_array($fact->status, \App\Models\Fact::SETTLED, true);
    $form = old('form');
@endphp
<a class="back-link" href="{{ route('knowledge.facts') }}"><x-icon name="arrow-left" />Facts</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $fact->attribute }}: {{ $fact->current() }}</h1>
        <p class="muted">
            @if ($product)
                <a href="{{ route('knowledge.facts', ['product' => $fact->site_id, 'show' => 'all']) }}">{{ $product->title ?: '#'.$fact->site_id }}</a>{{ $product->sku ? ' · '.$product->sku : '' }}
            @else
                Product #{{ $fact->site_id }}
            @endif
            · {{ \App\Models\Statement::KINDS[$fact->kind] ?? $fact->kind }}
            @if ($families->isNotEmpty())
                · {{ $families->pluck('name')->join(', ') }}
            @endif
        </p>
        <div class="cluster">
            <span class="chip {{ $agreementChips[$fact->agreement] ?? '' }}">{{ \App\Models\Fact::AGREEMENTS[$fact->agreement] ?? $fact->agreement }}</span>
            <span class="chip {{ $statusChips[$fact->status] ?? '' }}">{{ \App\Models\Fact::STATUSES[$fact->status] ?? $fact->status }}</span>
            <span class="chip {{ $fact->visibility === 'public' ? 'chip-brass' : '' }}"><x-icon :name="$fact->visibility === 'public' ? 'users' : 'lock'" />{{ \App\Models\Fact::VISIBILITIES[$fact->visibility] ?? $fact->visibility }}</span>
        </div>
    </div>
    @include('work._discussion-link')
</div>

@if ($fact->status === 'changed')
    <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>The sources changed after this fact was reviewed. Look at them again and decide. Until then it stays internal.</span></p>
@endif
@if ($fact->isCorrected())
    <p class="alert alert-info"><x-icon name="pencil" /><span>Corrected to <strong>{{ $fact->current() }}</strong>. The sources say {{ $fact->shown() }}.</span></p>
@endif
@if ($errors->any())
    <div class="alert alert-error" role="alert" id="desk-errors" tabindex="-1"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

<div class="dash-grid">
    <section class="card stack" aria-labelledby="decide">
        <h2 id="decide">Decision</h2>
        <p class="muted">
            @if ($fact->reviewed_at)
                {{ \App\Models\Fact::STATUSES[$fact->status] ?? $fact->status }} by {{ $who($reviewer) }}, {{ $fact->reviewed_at->format('j M Y, H:i') }}.
            @else
                Nobody has decided on this fact yet.
            @endif
            @if ($fact->agreement === 'conflict')
                The sources disagree:
                @if ($fact->basis === 'tie')
                    sources of the same kind say different things, so the value shown is what most of them say.
                @else
                    the value shown is the one the best-ranked source gives.
                @endif
            @endif
        </p>
        @if ($canDecide)
            <div class="stack-sm">
                @if ($fact->agreement !== 'none' && ($fact->status !== 'approved' || $fact->isCorrected()))
                    <form method="post" action="{{ route('knowledge.facts.decide', $fact->id) }}" class="stack-sm">
                        @csrf
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="form" value="approve">
                        <div class="field">
                            <label class="label" for="approve-reason">Note <span class="muted">(optional)</span></label>
                            <input class="input" id="approve-reason" name="reason" maxlength="{{ \App\Knowledge\FactDesk::REASON_MAX }}" value="{{ $form === 'approve' ? old('reason') : '' }}" autocomplete="off">
                        </div>
                        <p><button type="submit" class="btn"><x-icon name="check" />Approve: {{ $fact->shown() }} is right</button></p>
                    </form>
                @endif

                <details class="disclosure" @if (in_array($form, ['correct'], true)) open @endif>
                    <summary>Correct it</summary>
                    <form method="post" action="{{ route('knowledge.facts.decide', $fact->id) }}" class="stack-sm">
                        @csrf
                        <input type="hidden" name="action" value="correct">
                        <input type="hidden" name="form" value="correct">
                        <div class="form-row">
                            <div class="field">
                                <label class="label" for="correct-value">True value</label>
                                <input class="input" id="correct-value" name="value" required maxlength="500" value="{{ $form === 'correct' ? old('value') : ($fact->own_value ?? $fact->value) }}" autocomplete="off" @if ($form === 'correct' && $errors->has('value')) aria-invalid="true" aria-describedby="desk-errors" @endif>
                            </div>
                            <div class="field">
                                <label class="label" for="correct-unit">Unit <span class="muted">(optional)</span></label>
                                <input class="input" id="correct-unit" name="unit" maxlength="40" value="{{ $form === 'correct' ? old('unit') : ($fact->isCorrected() ? $fact->own_unit : $fact->unit) }}" autocomplete="off">
                            </div>
                        </div>
                        <div class="field">
                            <label class="label" for="correct-reason">Why</label>
                            <textarea class="input" id="correct-reason" name="reason" rows="2" required maxlength="{{ \App\Knowledge\FactDesk::REASON_MAX }}" @if ($form === 'correct' && $errors->has('reason')) aria-invalid="true" aria-describedby="desk-errors" @endif>{{ $form === 'correct' ? old('reason') : '' }}</textarea>
                            <p class="hint">For example: "The 2026 datasheet says 8 m; the old page was never updated."</p>
                        </div>
                        <p><button type="submit" class="btn btn-secondary"><x-icon name="pencil" />Save the correction</button></p>
                    </form>
                </details>

                @if ($fact->status !== 'rejected')
                    <details class="disclosure" @if ($form === 'reject') open @endif>
                        <summary>Reject it</summary>
                        <form method="post" action="{{ route('knowledge.facts.decide', $fact->id) }}" class="stack-sm">
                            @csrf
                            <input type="hidden" name="action" value="reject">
                            <input type="hidden" name="form" value="reject">
                            <p class="muted">A rejected fact is never used for answers or published. Its history stays.</p>
                            <div class="field">
                                <label class="label" for="reject-reason">Why it is not true for this product</label>
                                <textarea class="input" id="reject-reason" name="reason" rows="2" required maxlength="{{ \App\Knowledge\FactDesk::REASON_MAX }}" @if ($form === 'reject' && $errors->has('reason')) aria-invalid="true" aria-describedby="desk-errors" @endif>{{ $form === 'reject' ? old('reason') : '' }}</textarea>
                            </div>
                            <p><button type="submit" class="btn btn-danger"><x-icon name="x" />Reject</button></p>
                        </form>
                    </details>
                @endif

                @if ($fact->status !== 'draft')
                    <form method="post" action="{{ route('knowledge.facts.decide', $fact->id) }}">
                        @csrf
                        <input type="hidden" name="action" value="draft">
                        <input type="hidden" name="form" value="draft">
                        <button type="submit" class="btn btn-ghost"><x-icon name="undo" />Send back for review</button>
                    </form>
                @endif
            </div>
        @else
            <p class="muted">Deciding on facts needs the switch "Edit facts and sources" (K1). Your CEO can give it to you.</p>
        @endif
        @if ($card)
            <p class="row-meta">Review card: {{ \App\Models\Card::STATUSES[$card->status] ?? $card->status }} ({{ \App\Models\Card::KINDS[$card->kind] ?? $card->kind }}, topic {{ $card->topic }}).</p>
        @endif
    </section>

    <section class="card stack" aria-labelledby="visibility">
        <h2 id="visibility">Visibility</h2>
        @if ($fact->visibility === 'public')
            @if ($inPublic)
                <p class="muted">Public, and in the public copy since batch {{ $inPublic['batch_number'] }}. Anyone who can see it can keep it internal: it then leaves the public copy at once.</p>
            @else
                <p class="muted">Public: it goes into the public copy with the next signed publish batch. Anyone who can see it can keep it internal.</p>
            @endif
            <form method="post" action="{{ route('knowledge.facts.visibility', $fact->id) }}" class="stack-sm">
                @csrf
                @method('PUT')
                <input type="hidden" name="visibility" value="internal">
                <input type="hidden" name="form" value="internal">
                <div class="field">
                    <label class="label" for="internal-reason">Why <span class="muted">(optional)</span></label>
                    <input class="input" id="internal-reason" name="reason" maxlength="{{ \App\Knowledge\FactDesk::REASON_MAX }}" value="{{ $form === 'internal' ? old('reason') : '' }}" autocomplete="off">
                </div>
                <p><button type="submit" class="btn btn-secondary"><x-icon name="lock" />Keep internal</button></p>
            </form>
        @else
            <p class="muted">Internal: it is used inside the company and never shown to customers.</p>
            @if ($holder)
                <p class="alert alert-warning"><x-icon name="lock" /><span><strong>{{ $holder }} asked to keep this internal</strong> on {{ $fact->held_internal_at->format('j M Y') }}. The reason is in the history below. Making it public lifts the request; talk to them first.</span></p>
            @endif
            @if ($canPublish && $settled && ! $kindAllowed)
                <p class="muted">
                    @if ($policySigned)
                        The signed policy keeps {{ mb_strtolower(\App\Models\Statement::KINDS[$fact->kind] ?? $fact->kind) }} facts internal, so this one cannot be made public.
                    @else
                        The policy table is not signed yet, so no fact can be made public.
                    @endif
                    <a href="{{ route('publish.policy') }}">See the policy table</a>
                </p>
            @elseif ($canPublish && $settled)
                <form method="post" action="{{ route('knowledge.facts.visibility', $fact->id) }}" class="stack-sm">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="visibility" value="public">
                    <input type="hidden" name="form" value="public">
                    <div class="field">
                        <label class="label" for="public-reason">Why customers may see it</label>
                        <input class="input" id="public-reason" name="reason" required maxlength="{{ \App\Knowledge\FactDesk::REASON_MAX }}" value="{{ $form === 'public' ? old('reason') : '' }}" autocomplete="off" @if ($form === 'public' && $errors->has('reason')) aria-invalid="true" aria-describedby="desk-errors" @endif>
                        <p class="hint">It goes into the public copy only with a signed publish batch, which checks it again.</p>
                    </div>
                    <p><button type="submit" class="btn btn-secondary"><x-icon name="users" />Make public</button></p>
                </form>
            @elseif ($canPublish)
                <p class="muted">Approve or correct it first: only a decided fact can be made public.</p>
            @endif
        @endif
    </section>
</div>

<section class="stack" aria-labelledby="sources">
    <h2 id="sources">Sources</h2>
    @if ($links->isEmpty())
        <div class="card empty"><p class="muted">No statement of the latest sources says this any more.</p></div>
    @else
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">What each source says about {{ $fact->attribute }}</caption>
                <thead>
                    <tr>
                        <th scope="col">Source</th>
                        <th scope="col">Says</th>
                        <th scope="col">Quote</th>
                        <th scope="col">Same as the fact</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($links as $link)
                        @php
                            $statement = $statements[$link->statement_id] ?? null;
                            $source = $sources[$link->catalog_source_id] ?? null;
                            $where = \App\Http\Controllers\Platform\FactController::where($source, $statement);
                        @endphp
                        <tr>
                            <td class="nowrap">
                                @if ($source)
                                    <a href="{{ route('knowledge.sources.show', $source->id) }}">{{ $where }}</a>
                                @else
                                    {{ $where }}
                                @endif
                                @if ($source)
                                    <span class="row-meta cell-sub">{{ $source->host }}</span>
                                @endif
                            </td>
                            <td>{{ $statement ? $statement->attribute.': '.$statement->shown() : '' }}</td>
                            <td>@if ($statement)<q>{{ \Illuminate\Support\Str::limit($statement->quote, 400) }}</q>@endif</td>
                            <td>
                                @if ($link->agrees)
                                    <span class="chip chip-success"><x-icon name="check" />Yes</span>
                                @else
                                    <span class="chip chip-danger"><x-icon name="x" />Says something else</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="card stack" aria-labelledby="history">
    <h2 id="history">History</h2>
    <p class="muted">Every change to this fact, newest first: what the sources said, and what each person decided and why. Lines are never changed or deleted.</p>
    @if ($events->isEmpty())
        <p class="muted">No history yet.</p>
    @else
        <ol class="list" aria-label="History of this fact">
            @foreach ($events as $event)
                <li class="row event">
                    <div class="row-main">
                        <span class="row-title">{{ $event->label() }}</span>
                        <span class="row-meta">{{ $who($event->user) }} · <time datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->format('j M Y, H:i') }}</time></span>
                        @foreach ($event->differences() as $label => [$old, $new])
                            <span class="change"><b>{{ $label }}:</b> {{ $old !== null ? $old.' → ' : '' }}{{ $new ?? 'none' }}</span>
                        @endforeach
                        @if ($event->reason)
                            <span class="change"><b>Why:</b> {{ $event->reason }}</span>
                        @endif
                    </div>
                    @if ($canBulk && $event->action === 'bulk_approved' && $event->batch && $fact->status === 'approved')
                        <form method="post" action="{{ route('knowledge.facts.undo', $event->batch) }}">
                            @csrf
                            <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="undo" />Undo this bulk approval</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ol>
        @include('pagination', ['paginator' => $events])
    @endif
</section>
@endsection
