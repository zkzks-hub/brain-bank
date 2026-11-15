{{-- The short privacy notice on the screens that sign in or create an account (quality review M6). --}}
<p class="hint privacy-notice">
    {{ config('app.name') }} keeps an activity log of sign-ins and changes, with the network address and browser, to protect accounts.
    Addresses and browsers are removed after {{ \App\Support\Retention::MONTHS }} months.
    <a href="{{ route('help.show', 'privacy') }}">Privacy</a>
</p>
