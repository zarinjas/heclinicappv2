<?php

namespace App\Providers;

use App\Services\AppSettingsService;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AppSettingsService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->make(AppSettingsService::class)->applyToConfig();
        Passport::authorizationView('admin.mcp.authorize');
        Passport::defaultScopes(['mcp:use']);
    }
}
