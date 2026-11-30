{{--
    A script file of this site (public/js), loaded with the response's nonce: the
    Content-Security-Policy runs no other script (App\Http\Middleware\SecurityHeaders).
    Scripts only add to a page that works without them (docs/DESIGN.md).
--}}
@props(['src'])
@if ($nonce = request()->attributes->get(\App\Http\Middleware\SecurityHeaders::NONCE))
    <script src="{{ asset($src) }}?v={{ filemtime(public_path($src)) }}" nonce="{{ $nonce }}" defer></script>
@endif
