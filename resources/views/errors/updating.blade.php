{{-- Shown by App\Http\Middleware\HoldDuringUpdate while a deploy waits for its migrations.
     Standalone on purpose: no session, no sign-in, no database. No automatic reload: it would interrupt
     someone reading with a screen reader (WCAG 2.2.1); the button reloads instead. --}}
<!doctype html>
{{-- The browser's theme from its cookie (App\Support\Theme): no session or account here. --}}
@php($pageTheme = \App\Support\Theme::fromCookie(request()))
<html lang="en" @if ($pageTheme !== 'system') data-theme="{{ $pageTheme }}" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="{{ $pageTheme === 'system' ? 'light dark' : $pageTheme }}">
    <title>Updating · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('img/favicon.svg') }}" type="image/svg+xml">
    @foreach (['css/tokens.css', 'css/app.css'] as $sheet)
        <link rel="stylesheet" href="{{ asset($sheet) }}?v={{ @filemtime(public_path($sheet)) }}">
    @endforeach
</head>
<body>
<div class="page">
    <header class="page-header">
        <a class="brand-link" href="{{ url('/') }}"><x-brand /></a>
    </header>
    <main id="main" class="page-main">
        <section class="card stack measure" aria-labelledby="updating">
            <h1 id="updating">{{ config('app.name') }} is being updated</h1>
            <p>This usually takes about a minute. Nothing you saved is lost.</p>
            <p><a class="btn" href="{{ $again }}">Try again</a></p>
            <p class="muted">If this page is still here after 10 minutes, tell your administrator.</p>
        </section>
    </main>
</div>
</body>
</html>
