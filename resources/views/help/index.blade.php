{{--
    Help home: search, then the reader's pages by section (App\Help\Manual).
    Signed in: in the app shell. Guests: the plain page, with the sign-in pages only.
--}}
@extends($viewer->isGuest() ? 'layout' : 'shell')

@section('title', $query !== '' ? 'Search Help' : 'Help')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Help</h1>
        @if ($viewer->isGuest())
            <p class="muted measure">Help with joining, signing in and getting back into your account. Every other help page opens after you sign in.</p>
        @else
            <p class="muted measure">{{ $intro }}</p>
        @endif
    </div>
    @if ($viewer->isGuest())
        <div class="page-head-actions">
            <a class="btn btn-secondary" href="{{ url('/') }}"><x-icon name="arrow-left" />Back to sign in</a>
        </div>
    @endif
</div>

<div class="card stack-sm">
    @include('help._search', ['id' => 'help-search', 'query' => $query])
    @unless ($viewer->isGuest())
        <p class="hint">You see the pages for your role: <strong>{{ $viewer->label() }}</strong>. Each screen also has a <strong>Help</strong> link at the top that opens its page.</p>
    @endunless
</div>

@if ($results !== null)
    <section class="stack" aria-labelledby="help-results">
        <div class="cluster help-results-head">
            <h2 id="help-results">{{ count($results) }} {{ \Illuminate\Support\Str::plural('page', count($results)) }} for “{{ $query }}”</h2>
            <a href="{{ route('help') }}">Clear search</a>
        </div>
        @if ($results)
            <ol class="card list help-results">
                @foreach ($results as $result)
                    <li class="stack-sm">
                        <a class="help-result-title" href="{{ route('help.show', $result['page']['name']) }}">{{ $result['page']['title'] }}</a>
                        <span class="row-meta">{{ \App\Help\Manual::SECTIONS[$result['page']['section']] }} · {{ $result['page']['summary'] }}</span>
                        @if ($result['snippet'])
                            <p class="help-snippet">{{ $result['snippet']['before'] }}<mark>{{ $result['snippet']['match'] }}</mark>{{ $result['snippet']['after'] }}</p>
                        @endif
                        @if ($result['headings'])
                            <ul class="help-result-headings" aria-label="Parts of {{ $result['page']['title'] }}">
                                @foreach ($result['headings'] as $heading)
                                    <li><a href="{{ route('help.show', $result['page']['name']) }}#{{ $heading['id'] }}"><x-icon name="arrow-right" />{{ $heading['text'] }}</a></li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ol>
        @else
            <div class="card empty">
                <svg class="empty-art" viewBox="0 0 120 80" aria-hidden="true" focusable="false">
                    <rect class="drawer" x="2" y="2" width="116" height="34" rx="6"/><rect class="pull" x="46" y="17" width="28" height="4" rx="2"/>
                    <rect class="drawer" x="2" y="44" width="116" height="34" rx="6"/><rect class="pull-kept" x="46" y="59" width="28" height="4" rx="2"/>
                </svg>
                <p><strong>No help page matches these words.</strong></p>
                <p class="muted measure">Try fewer words, or the label you see on the screen. The full list of your pages is below.</p>
            </div>
        @endif
    </section>
@endif

@php($first = array_slice(array_values(array_values($guides)[0]['sections'] ?? [])[0]['pages'] ?? [], 0, 2))
@if (! $viewer->isGuest() && $first && $results === null)
    <p class="alert alert-info">
        <x-icon name="info" />
        <span><strong>{{ $viewer->isSuperAdmin() ? 'Running '.config('app.name').'?' : 'New to '.config('app.name').'?' }}</strong>
            Read
            @foreach ($first as $item)
                <a href="{{ route('help.show', $item['name']) }}">{{ $item['title'] }}</a>@if (! $loop->last), then @endif
            @endforeach
            first. Every page ends with a link to the next one, so you can read Help in order.
        </span>
    </p>
@endif

@foreach ($guides as $guideKey => $guide)
    <section class="stack" aria-labelledby="help-guide-{{ $guideKey }}">
        @if ($guide['label'])
            <div class="stack-sm help-guide-head">
                <h2 id="help-guide-{{ $guideKey }}">{{ $guide['label'] }}</h2>
                <p class="muted measure">{{ $guide['intro'] }}</p>
            </div>
        @else
            <h2 id="help-guide-{{ $guideKey }}" @class(['visually-hidden' => $results === null])>All your help pages</h2>
        @endif
        <div class="help-sections">
            @foreach ($guide['sections'] as $key => $section)
                <section class="card stack-sm" aria-labelledby="help-section-{{ $guideKey }}-{{ $key }}">
                    <h3 id="help-section-{{ $guideKey }}-{{ $key }}">{{ $section['label'] }}</h3>
                    <ul class="list">
                        @foreach ($section['pages'] as $item)
                            <li class="row-main">
                                <a class="help-result-title" href="{{ route('help.show', $item['name']) }}">{{ $item['title'] }}</a>
                                <span class="row-meta">{{ $item['summary'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    </section>
@endforeach
@endsection
