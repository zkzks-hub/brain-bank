{{--
    One help page. Wide screens: the reader's pages in a side list beside the text.
    Phones: the list is a <details> menu above the text. $html is rendered by
    App\Help\Manual::render(): raw HTML stripped, unsafe links dropped.
--}}
@extends($viewer->isGuest() ? 'layout' : 'shell')

@section('title', $page['title'].' · Help')

@section('content')
<div class="help-layout">
    <nav class="help-nav" id="help-pages" aria-label="Help pages">
        @include('help._search', ['id' => 'help-search', 'compact' => true])
        @include('help._pages', ['current' => $page['name'], 'prefix' => 'help-nav'])
    </nav>

    <article class="help-article stack" aria-labelledby="help-title">
        <nav aria-label="Breadcrumb">
            <ol class="crumbs">
                <li><a href="{{ route('help') }}">Help</a></li>
                @if ($guide)
                    <li><span>{{ $guide }}</span></li>
                @endif
                <li><span>{{ $section }}</span></li>
            </ol>
        </nav>

        <header class="stack-sm">
            <h1 id="help-title">{{ $page['title'] }}</h1>
            <p class="help-lead">{{ $page['summary'] }}</p>
        </header>

        <details class="help-nav-phone card" id="help-pages-phone">
            <summary><x-icon name="book" />All help pages<x-icon name="chevron-down" /></summary>
            <nav class="stack-sm" aria-label="Help pages">
                @include('help._search', ['id' => 'help-search-phone', 'compact' => true])
                @include('help._pages', ['current' => $page['name'], 'prefix' => 'help-phone'])
            </nav>
        </details>

        @if (count($contents) >= 3)
            <nav class="help-toc" aria-labelledby="help-on-this-page">
                <h2 id="help-on-this-page" class="eyebrow">On this page</h2>
                <ul>
                    @foreach ($contents as $heading)
                        <li><a href="#{{ $heading['id'] }}">{{ $heading['text'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif

        <div class="card prose">
            {!! $html !!}
        </div>

        @if ($previous || $next)
            <nav class="help-pager" aria-label="More help">
                @if ($previous)
                    <a class="help-pager-link" href="{{ route('help.show', $previous['name']) }}" rel="prev">
                        <span class="eyebrow"><x-icon name="arrow-left" />Previous</span>
                        <span class="help-pager-title">{{ $previous['title'] }}</span>
                    </a>
                @endif
                @if ($next)
                    <a class="help-pager-link help-pager-next" href="{{ route('help.show', $next['name']) }}" rel="next">
                        <span class="eyebrow">Next<x-icon name="arrow-right" /></span>
                        <span class="help-pager-title">{{ $next['title'] }}</span>
                    </a>
                @endif
            </nav>
        @endif

        @if ($viewer->isGuest())
            <p><a class="btn btn-secondary" href="{{ url('/') }}"><x-icon name="arrow-left" />Back to sign in</a></p>
        @endif
    </article>
</div>
@endsection
