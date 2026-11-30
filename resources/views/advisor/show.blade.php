{{--
    One website advisor conversation (plan A14; docs/ADVISOR.md): each question, the checked answer with its
    numbered published facts, the products shown, what the check left out, what is missing, the colleague
    offered and why, and the visitor's rating. Costs for CEOs and the Super Admin.
--}}
@extends('shell')

@section('title', 'Conversation · Website advisor')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <p><a href="{{ route('advisor') }}"><x-icon name="arrow-left" />Website advisor</a></p>
        <h1>Conversation</h1>
        @if ($conversation)
            <p class="muted measure">
                Started <time datetime="{{ $conversation->started_at->toIso8601String() }}">{{ $conversation->started_at->format('j M Y, H:i') }}</time> UTC
                @if ($conversation->page) on {{ preg_replace('#^https?://#', '', $conversation->page) }}@endif.
                {{ number_format($conversation->turns) }} {{ $conversation->turns === 1 ? 'question' : 'questions' }}@if ($showCost), ${{ number_format(\App\Billing\Pricing::price($company, (float) $conversation->cost), 4) }}@endif.
            </p>
            <p class="cluster">
                <span class="chip"><x-icon name="chat" />Reference {{ \App\Advisor\Advisor::ref($conversation) }}</span>
                @if ($conversation->lead_at)
                    <span class="chip chip-success"><x-icon name="check-circle" />Enquiry sent <time datetime="{{ $conversation->lead_at->toIso8601String() }}">{{ $conversation->lead_at->format('j M Y, H:i') }}</time> UTC</span>
                @endif
            </p>
        @endif
    </div>
</div>

@if ($unreachable)
    @include('advisor._unreachable')
@else
    @if ($conversation->handoff_reason || $conversation->need)
        <section class="card stack" aria-labelledby="need">
            <h2 id="need">What the visitor needs</h2>
            @if ($conversation->handoff_reason)
                <p><span class="chip chip-info"><x-icon name="forward" />Colleague offered: {{ \App\Advisor\Advisor::HANDOFF_LABELS[$conversation->handoff_reason] ?? $conversation->handoff_reason }}</span></p>
            @endif
            @if ($conversation->need)
                <dl class="details">
                    @foreach (\App\Advisor\Advisor::NEED_FIELDS as $field => $label)
                        @if (! empty($conversation->need[$field]))
                            <div><dt>{{ $label }}</dt><dd>{{ $conversation->need[$field] }}</dd></div>
                        @endif
                    @endforeach
                </dl>
                <p class="hint measure">In the visitor's own words, as they told them.</p>
            @endif
        </section>
    @endif

    <ol class="ask-thread" role="list" aria-label="Questions and answers">
        @foreach ($messages as $m)
            @php $p = 't'.$m->turn.'-'; @endphp
            <li class="ask-turn" id="turn-{{ $m->turn }}">
                <p class="ask-question"><span class="visually-hidden">The visitor asked: </span>{{ $m->question }}</p>
                <div class="card ask-answer">
                    <p class="cluster">@include('advisor._status', ['message' => $m])</p>
                    @foreach ((array) $m->answer as $sentence)
                        <p>
                            {{ $sentence['text'] }}
                            @foreach ($sentence['sources'] as $n)
                                <a class="cite" href="#{{ $p }}s{{ $n }}" aria-label="Fact {{ $n }}">{{ $n }}</a>
                            @endforeach
                        </p>
                    @endforeach
                    @if ($m->clarify)
                        <p><span class="visually-hidden">The advisor asked back: </span><em>{{ $m->clarify }}</em></p>
                    @endif
                    @if ($m->missing)
                        <p class="alert alert-warning"><x-icon name="gap" /><span>Missing: {{ $m->missing }}</span></p>
                    @endif
                    @if ($m->status === 'failed' && $m->error)
                        <p class="alert alert-error"><x-icon name="alert-triangle" /><span>{{ $m->error }}</span></p>
                    @endif
                    @if ((array) $m->products !== [])
                        <p class="row-meta">Products shown:
                            @foreach ($m->products as $product)
                                @php $url = \App\Advisor\Retrieval::url($product['url'] ?? null); @endphp
                                @if ($url)<a href="{{ $url }}" rel="noopener noreferrer">{{ $product['title'] }}</a>@else{{ $product['title'] }}@endif{{ $loop->last ? '' : ',' }}
                            @endforeach
                        </p>
                    @endif
                    <p class="row-meta"><time datetime="{{ $m->created_at->toIso8601String() }}">{{ $m->created_at->format('j M Y, H:i') }}</time> UTC @if ($m->ms) · {{ number_format($m->ms / 1000, 1) }} s @endif @if ($showCost) · ${{ number_format(\App\Billing\Pricing::price($company, (float) $m->cost), 4) }} @endif</p>

                    @if ((array) $m->sources !== [])
                        <details class="disclosure ask-sources">
                            <summary>Published facts ({{ count($m->sources) }})</summary>
                            <ol class="source-list" role="list">
                                @foreach ($m->sources as $s)
                                    <li id="{{ $p }}s{{ $s['n'] }}" class="stack-sm">
                                        <span class="cluster">
                                            <span class="source-number" aria-hidden="true">{{ $s['n'] }}</span>
                                            <span class="visually-hidden">Fact {{ $s['n'] }}:</span>
                                        </span>
                                        <span>
                                            @if ($factLinks)
                                                <a href="{{ route('knowledge.facts.show', $s['fact_id']) }}">{{ $s['product'] }}: {{ $s['attribute'] }}: {{ $s['value'] }}</a>
                                            @else
                                                {{ $s['product'] }}: {{ $s['attribute'] }}: {{ $s['value'] }}
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                    @if ((array) $m->removed !== [])
                        <details class="disclosure">
                            <summary>Left out by the check ({{ count($m->removed) }})</summary>
                            <p class="muted measure">Every sentence must rest on a published fact, with the same figures, and every product must be one the advisor was given. These were not, so the visitor did not see them.</p>
                            <ul class="answer-list" role="list">
                                @foreach ($m->removed as $r)
                                    <li>{{ $r['text'] }} <span class="muted">· {{ ['product' => 'Names a product it was not given'][$r['reason']] ?? \App\Knowledge\Testing::REASONS[$r['reason']] ?? $r['reason'] }}</span></li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
@endif
@endsection
