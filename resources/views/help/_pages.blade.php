{{-- The reader's help pages by section. $sections from App\Help\Manual::sectionsFor(); $current: the open page's name; $prefix: unique ids. --}}
<a class="help-nav-link help-nav-home" href="{{ route('help') }}"><x-icon name="book" />Help home</a>
@foreach ($sections as $key => $section)
    <p class="help-nav-heading" id="{{ $prefix }}-{{ $key }}">{{ $section['label'] }}</p>
    <ul aria-labelledby="{{ $prefix }}-{{ $key }}">
        @foreach ($section['pages'] as $item)
            <li><a class="help-nav-link" href="{{ route('help.show', $item['name']) }}" @if ($item['name'] === ($current ?? null)) aria-current="page" @endif>{{ $item['title'] }}</a></li>
        @endforeach
    </ul>
@endforeach
