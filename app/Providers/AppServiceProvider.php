<?php

namespace App\Providers;

use App\Ai\Caps;
use App\Help\Manual;
use App\Help\Viewer;
use App\Support\Health;
use App\Tenancy\Workspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The user manual, shown as Help. Its page headers are kept in one small file per deploy.
        $this->app->singleton(Manual::class, fn () => new Manual(
            base_path('docs/help'),
            storage_path('framework/cache/help-index.json'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every AI screen warns about caps at or past the alert line (plan 8.5).
        View::composer('platform.ai._tabs', fn ($view) => $view->with('capAlerts', app(Caps::class)->alerts()));

        // The Super Admin sees on every page when background work has stopped (App\Support\Health).
        View::composer('shell', fn ($view) => $view->with('healthAlerts', auth()->user()?->is_super_admin ? Health::banner() : []));

        // "Help for this screen": the help page that explains the current screen to this reader, if any.
        View::composer(['shell', 'auth.frame'], function ($view) {
            $viewer = Viewer::for(auth()->user(), Workspace::current()?->tenant);
            $view->with('helpViewer', $viewer)
                ->with('helpPage', app(Manual::class)->forScreen(request()->route()?->getName(), $viewer));
        });

        // Client site connectors (docs/CONNECTOR.md): enough for a family push, little for guessing.
        // The answer says when to try again (Retry-After), so the plugin waits just long enough.
        RateLimiter::for('connector', fn (Request $request) => Limit::perMinute(120)->by($request->ip())
            ->response(fn (Request $request, array $headers) => response()->json(['error' => 'rate_limited'], 429, $headers)));
        // The advisor (docs/ADVISOR.md): every visitor of a site arrives from that site's server, so the limit per address is wider;
        // the visitor, the conversation and the company's day have their own limits (App\Advisor\Advisor).
        RateLimiter::for('advisor', fn (Request $request) => Limit::perMinute(600)->by('advisor|'.$request->ip())
            ->response(fn (Request $request, array $headers) => response()->json(['error' => 'rate_limited'], 429, $headers)));
        // Messages (docs/MESSAGES.md): sending, and the check an open screen makes every few seconds, each with its own
        // count per person, so a few open screens never use up the limit of the forms.
        RateLimiter::for('messages-send', fn (Request $request) => Limit::perMinute(30)->by('messages-send|'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('messages-news', fn (Request $request) => Limit::perMinute(60)->by('messages-news|'.($request->user()?->id ?: $request->ip()))
            ->response(fn (Request $request, array $headers) => response()->json(['error' => 'rate_limited'], 429, $headers)));
    }
}
