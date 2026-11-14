<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#F3F6F4" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0B1513" media="(prefers-color-scheme: dark)">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('img/favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('img/apple-touch-icon.png') }}">
    <link rel="preload" href="{{ asset('fonts/source-sans-3-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
    @foreach (['css/tokens.css', 'css/app.css'] as $sheet)
        <link rel="stylesheet" href="{{ asset($sheet) }}?v={{ filemtime(public_path($sheet)) }}">
    @endforeach
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
@hasSection('body')
    @yield('body')
@else
    <div class="page">
        <header class="page-header">
            <a class="brand-link" href="{{ url('/') }}"><x-brand /></a>
            @auth
                <span class="muted">{{ auth()->user()->name }}</span>
            @endauth
        </header>
        <main id="main" class="page-main">
            @yield('content')
        </main>
    </div>
@endif
</body>
</html>
