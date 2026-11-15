Hello {{ $name }},

@if ($kind === 'instant')
{{ count($lines) + $more === 1 ? 'There is something new for you' : 'There are '.(count($lines) + $more).' new things for you' }} in {{ config('app.name') }}:
@else
Since your last {{ $kind === 'weekly' ? 'weekly' : 'daily' }} email, {{ count($lines) + $more === 1 ? 'one thing is' : (count($lines) + $more).' things are' }} new for you in {{ config('app.name') }}:
@endif
@foreach ($lines as $line)

- {{ $line['title'] }}
@if ($line['body'])
  {{ $line['body'] }}
@endif
  {{ $line['company'] ? $line['company'].', ' : '' }}{{ $line['at'] }}
  Open: {{ $line['url'] }}
@endforeach
@if ($more > 0)

And {{ $more }} more on your notifications:
{{ $bellUrl }}
@endif

The links open the exact page after you sign in.

You get these emails {{ $when }}. Choose right away, a daily or weekly digest, or no email, and which kinds you want, on your profile:
{{ $settingsUrl }}

Stop these emails (you still see everything under the bell):
{{ $stopUrl }}
