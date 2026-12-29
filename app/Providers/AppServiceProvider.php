<?php

namespace App\Providers;

use App\Http\Middleware\RequiresDashboardPassword;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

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
        // Livewire only repeats the middleware it knows, so without this a page stays usable after signing out.
        Livewire::addPersistentMiddleware(RequiresDashboardPassword::class);
    }
}
