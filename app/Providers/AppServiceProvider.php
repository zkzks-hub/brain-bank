<?php

namespace App\Providers;

use App\Ai\Caps;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every AI screen warns about caps at or past the alert line (plan 8.5).
        View::composer('platform.ai._tabs', fn ($view) => $view->with('capAlerts', app(Caps::class)->alerts()));

        // Client site connectors (docs/CONNECTOR.md): enough for a family push, little for guessing.
        RateLimiter::for('connector', fn (Request $request) => Limit::perMinute(120)->by($request->ip())
            ->response(fn () => response()->json(['error' => 'rate_limited'], 429)));
    }
}
