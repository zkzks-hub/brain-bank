Hello {{ $name }},

Someone asked to set a new password for your {{ config('app.name') }} account.

Open this link to choose a new password:
{{ $link }}

The link works once and expires in 60 minutes. If you did not ask for it, ignore this email: your password stays the same.
