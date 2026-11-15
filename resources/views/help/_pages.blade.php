{{-- The reader's help pages by guide and section. $guides from App\Help\Manual::guidesFor(); $current: the open page's name; $prefix: unique ids. --}}
<a class="help-nav-link help-nav-home" href="{{ route('help') }}"><x-icon name="book" />Help home</a>
@foreach ($guides as $guideKey => $guide)
    @if ($guide['label'])
        <p class="help-nav-guide">{{ $guide['label'] }}</p>
    @endif
    @foreach ($guide['sections'] as $key => $section)
        <p class="help-nav-heading" id="{{ $prefix }}-{{ $guideKey }}-{{ $key }}">{{ $section['label'] }}</p>
        <ul aria-labelledby="{{ $prefix }}-{{ $guideKey }}-{{ $key }}">
            @foreach ($section['pages'] as $item)
                <li><a class="help-nav-link" href="{{ route('help.show', $item['name']) }}" @if ($item['name'] === ($current ?? null)) aria-current="page" @endif>{{ $item['title'] }}</a></li>
            @endforeach
        </ul>
    @endforeach
@endforeach
