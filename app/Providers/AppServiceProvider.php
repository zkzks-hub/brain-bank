<?php

namespace App\Providers;

use App\Ai\Caps;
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
    }
}
