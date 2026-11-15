Hello {{ $name }},

{{ $cards === 1 ? '1 card waits' : number_format($cards).' cards wait' }} for you in {{ $company }}. That is about {{ $minutes }} {{ $minutes === 1 ? 'minute' : 'minutes' }} of reviewing{{ $cards > \App\Knowledge\Review::MAX_CARDS ? ', in short sessions of up to '.\App\Knowledge\Review::MAX_CARDS.' cards' : '' }}.
@if ($families !== [])

Most waiting:
@foreach ($families as $family)
- {{ $family['name'] }}: {{ $family['cards'] === 1 ? '1 card' : $family['cards'].' cards' }}{{ $family['conflicts'] > 0 ? ' ('.$family['conflicts'].' where the sources disagree)' : '' }}
@endforeach
@endif

@if ($link)
Open your cards with this link. It signs you in, works once and expires in {{ \App\Knowledge\WeeklyEmails::LINK_HOURS }} hours:
{{ $link }}
@if ($twoStep)

You will still be asked for your two-step code.
@endif

After that, or on another device, sign in as usual:
{{ $reviewUrl }}
@else
Open Review and sign in as usual:
{{ $reviewUrl }}
@endif

You get this email {{ $when }}, only when cards wait for you. Change the day and the hour, or turn it off, on your profile:
{{ $profileUrl }}

Stop these emails:
{{ $stopUrl }}
