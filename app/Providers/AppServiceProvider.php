<?php

namespace App\Providers;

use App\Services\WorkingCalendar;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

/**
 * Application service provider. It builds the WorkingCalendar from the tickets config; authorization
 * and rate limits are in AuthorizationServiceProvider.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WorkingCalendar::class, fn () => new WorkingCalendar(
            (string) config('tickets.working_day_start'),
            (string) config('tickets.working_day_end'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (filter_var(env('FORCE_HTTPS', false), FILTER_VALIDATE_BOOLEAN)) {
            URL::forceScheme('https');
        }
    }
}
