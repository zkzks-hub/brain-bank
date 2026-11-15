@foreach ($new as [$title, $text])
{!! $title !!}.
{!! $text !!}

@endforeach
@foreach ($reminders as [$title, $text])
Still open: {!! $title !!}.
{!! $text !!}

@endforeach
@foreach ($events as $line)
{!! $line !!}

@endforeach
@foreach ($notes as $line)
{!! $line !!}

@endforeach
@foreach ($resolved as [$title, $text])
{!! $title !!}. {!! $text !!}

@endforeach
@if ($open)
Also still open: {!! implode('; ', $open) !!}.

@endif
To see everything at once, run php artisan brainbank:check over SSH. You get one email when a problem starts, a reminder each day while it lasts, and one when it ends; errors at most once an hour.

{{ url('/') }}
