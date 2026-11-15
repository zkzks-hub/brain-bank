{{--
    One question in Ask and its answer: being answered, waiting for AI or failed (try again), or done.
    A knowledge answer: its sentences, each with numbered sources (staff-only ones marked), what is
    missing, the sources and what the check removed; when the knowledge has no answer, send it to the
    open board, and ask for a general answer where the company allows it. A general answer is marked
    "Not from the knowledge base". A question with no family that could be told asks for one.
--}}
@php
    $sources = collect($m->sources ?? [])->keyBy('ref');
    $sentences = $m->sentences ?? [];
    $numbers = [];
    foreach ($sentences as $sentence) {
        foreach ($sentence['sources'] ?? [] as $ref) {
            $numbers[$ref] ??= count($numbers) + 1;
        }
    }
    $cited = collect($numbers)->keys()->map(fn ($ref) => $sources[$ref] ?? null)->filter();
    $staffOnly = fn (array $sentence) => collect($sentence['sources'] ?? [])->contains(fn ($ref) => ! ($sources[$ref]['public'] ?? false));
    $typeLabel = ['spec' => 'Specification', 'answer' => 'Answer found true'];
    $board = $m->asked_question_id ? ($asked[$m->asked_question_id] ?? null) : null;
    $state = $board ? ($states[$board->id] ?? 'open') : null;
    $usedFamilies = $cited->pluck('family')->filter()->unique()->values();
    $p = 'm'.$m->id.'-';
@endphp
<li class="ask-turn" id="m-{{ $m->id }}">
    <p class="ask-question"><span class="visually-hidden">You asked: </span>{{ $m->question }}</p>
    <div @class(['card', 'ask-answer', 'ask-general' => $m->kind === 'general'])>
        @if ($m->busy())
            <p class="ask-working" role="status"><x-icon name="clock" />Brain Bank is answering. It usually takes under half a minute.</p>
        @elseif (in_array($m->status, ['waiting', 'failed'], true))
            <p class="alert {{ $m->status === 'waiting' ? 'alert-warning' : 'alert-error' }}"><x-icon name="alert-triangle" /><span>{{ $m->status === 'waiting' ? 'It waits for AI: ' : 'It could not be answered: ' }}{{ $m->error ?: 'no reason was given.' }}</span></p>
            <p class="muted measure">{{ $m->status === 'waiting' ? 'No model may read '.$company->name.'\'s internal knowledge right now, or your budget or a cap is used. Ask the Super Admin, then try again.' : 'Try again; if it fails again, tell the Super Admin.' }}</p>
            <form method="post" action="{{ route('ask.retry', $m->id) }}">
                @csrf
                <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="undo" />Try again</button>
            </form>
        @elseif ($m->kind === 'general')
            <p><span class="chip chip-brass"><x-icon name="info" />Not from the knowledge base</span></p>
            @foreach ($sentences as $sentence)
                <p>{{ $sentence['text'] }}</p>
            @endforeach
            @if ($sentences === [])
                <p class="muted">{{ $m->missing ?: 'No general answer came back.' }}</p>
            @endif
            <p class="hint measure">General knowledge, not checked by your colleagues and with no sources. Check it before you rely on it or pass it on.</p>
        @elseif ($m->needs_family)
            <p>Which product family is this about? No product code or family name in the question tells it.</p>
            <form class="stack-sm" method="post" action="{{ route('ask.follow', $m->ai_chat_id) }}">
                @csrf
                <input type="hidden" name="question" value="{{ $m->question }}">
                <label class="label" for="{{ $p }}family">Family</label>
                <select class="input" id="{{ $p }}family" name="family" required>
                    @foreach ($families as $f)
                        <option value="{{ $f->id }}">{{ $f->name }}</option>
                    @endforeach
                </select>
                <div><button type="submit" class="btn btn-sm">Ask about this family</button></div>
            </form>
        @else
            @if ($sentences !== [])
                @foreach ($sentences as $sentence)
                    <p>
                        {{ $sentence['text'] }}
                        @foreach ($sentence['sources'] as $ref)
                            <a class="cite" href="#{{ $p }}{{ $ref }}" aria-label="Source {{ $numbers[$ref] }}">{{ $numbers[$ref] }}</a>
                        @endforeach
                        @if ($staffOnly($sentence))
                            <span class="chip"><x-icon name="lock" />Staff only</span>
                        @endif
                    </p>
                @endforeach
            @endif
            @if (! $m->answered)
                <p class="alert alert-warning"><x-icon name="gap" /><span>{{ $sentences === [] ? 'The knowledge has no answer to this yet.' : 'The knowledge answers only part of this.' }}{{ $m->missing ? ' Missing: '.$m->missing : '' }}</span></p>
            @endif
            <p class="row-meta">
                @if ($usedFamilies->isNotEmpty())
                    From {{ $usedFamilies->implode(' and ') }}
                @elseif ($m->catalog_family_id)
                    Looked in {{ $familyNames[$m->catalog_family_id] ?? 'a family no longer listed' }}
                @endif
                · <time datetime="{{ ($m->done_at ?? $m->created_at)->toIso8601String() }}">{{ ($m->done_at ?? $m->created_at)->format('j M Y, H:i') }}</time>
            </p>

            @if ($cited->isNotEmpty())
                <details class="disclosure ask-sources" @if ($last) open @endif>
                    <summary>Sources ({{ $cited->count() }})</summary>
                    <ol class="source-list" role="list">
                        @foreach ($cited as $s)
                            <li id="{{ $p }}{{ $s['ref'] }}" class="stack-sm">
                                <span class="cluster">
                                    <span class="source-number" aria-hidden="true">{{ $numbers[$s['ref']] }}</span>
                                    <span class="visually-hidden">Source {{ $numbers[$s['ref']] }}:</span>
                                    <span class="chip chip-info">{{ $typeLabel[$s['type']] ?? $s['type'] }}</span>
                                    <span @class(['chip', 'chip-success' => $s['public']])>@if (! $s['public'])<x-icon name="lock" />@endif{{ $s['public'] ? 'Public' : 'Staff only' }}</span>
                                </span>
                                <span>
                                    @if ($factLinks && $s['type'] === 'spec')
                                        <a href="{{ route('knowledge.facts.show', $s['id']) }}">{{ $s['text'] }}</a>
                                    @else
                                        {{ $s['text'] }}
                                    @endif
                                </span>
                                @if ($s['type'] === 'answer')
                                    <span class="row-meta">{{ $s['label'] }}{{ isset($s['family']) ? ' · '.$s['family'] : '' }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </details>
            @endif
            @if (($m->removed ?? []) !== [])
                <details class="disclosure">
                    <summary>Left out by the check ({{ count($m->removed) }})</summary>
                    <p class="muted measure">Every sentence must rest on what your colleagues checked, with the same figures. These did not, so they are not part of the answer.</p>
                    <ul class="answer-list" role="list">
                        @foreach ($m->removed as $r)
                            <li>{{ $r['text'] }} <span class="muted">· {{ \App\Knowledge\Testing::REASONS[$r['reason']] ?? $r['reason'] }}</span></li>
                        @endforeach
                    </ul>
                </details>
            @endif

            @if ($board)
                <div class="cluster">
                    <span @class(['chip', 'chip-warning' => $state === 'open', 'chip-success' => $state === 'answered'])>{{ ['open' => 'On the open board', 'answered' => 'Answered on the board', 'dismissed' => 'Marked as not a gap', 'withdrawn' => 'Taken back from the board'][$state] }}</span>
                    @if ($state === 'open')
                        <form method="post" action="{{ route('ask.withdraw', $board) }}">
                            @csrf
                            <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="undo" />Take it back</button>
                        </form>
                    @elseif ($state === 'answered')
                        <form method="post" action="{{ route('ask.follow', $m->ai_chat_id) }}">
                            @csrf
                            <input type="hidden" name="question" value="{{ $m->question }}">
                            <input type="hidden" name="family" value="{{ $board->catalog_family_id }}">
                            <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="chat" />Ask again</button>
                        </form>
                    @endif
                </div>
            @elseif (! $m->answered)
                <div class="stack-sm">
                    <details class="disclosure">
                        <summary>Send it to the open board</summary>
                        <form class="stack-sm" method="post" action="{{ route('ask.board', $m->id) }}">
                            @csrf
                            <p class="hint measure">Colleagues who add knowledge in the family see the question and your name, and can answer it. Once their answer is found true you hear it, and Ask can answer it.</p>
                            <div class="field">
                                <label class="label" for="{{ $p }}board-family">Family</label>
                                <select class="input" id="{{ $p }}board-family" name="family" required>
                                    @foreach ($families as $f)
                                        <option value="{{ $f->id }}" @selected((int) $m->catalog_family_id === $f->id)>{{ $f->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div><button type="submit" class="btn btn-sm"><x-icon name="board" />Send to the open board</button></div>
                        </form>
                    </details>
                    @if ($general)
                        <form method="post" action="{{ route('ask.general', $m->id) }}">
                            @csrf
                            <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="info" />Get a general answer</button>
                        </form>
                    @endif
                </div>
            @endif
        @endif
    </div>
</li>
