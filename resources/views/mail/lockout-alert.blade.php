@if ($reason === 'codes')
The account {{ $name }} ({{ $email }}) had 5 wrong two-step codes in a row, so its code step is locked for 15 minutes.

Only someone who typed the right password reaches the code step. If the person did not do this, someone knows their password: ask them to set a new one with "Forgot your password?" now. The attempts, with their addresses and devices, are in the activity log.
@else
The account {{ $name }} ({{ $email }}) was locked out {{ $lockouts }} times in the last 24 hours after repeated failed sign-ins.

Each lock lasts 15 minutes and stops only the network, the browser or the new browsers the failures came from, so the person can still sign in from a browser they used before. If the person did not cause this, someone may be guessing the password. The sign-in attempts, with their addresses and devices, are in the activity log. You get this email at most once a day per account.
@endif

{{ url('/') }}
