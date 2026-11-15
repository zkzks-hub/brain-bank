Hello {{ $name }},

Two-step verification for your {{ config('app.name') }} account moved to a new phone on {{ $at->format('j M Y, H:i') }} UTC. Codes from the old phone no longer work, and every browser you trusted must be trusted again.

If you did this, there is nothing else to do.

If you did not, someone knows your password and had a code: set a new password now from "Forgot your password?" on the sign-in page, then ask your administrator to reset your two-step verification.
{{ url('/') }}
