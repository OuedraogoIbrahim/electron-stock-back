<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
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
        foreach (['immobilisation.view', 'immobilisation.manage', 'exercice.view', 'exercice.manage'] as $permission) {
            Gate::define($permission, fn (User $user) => (bool) $user->role && $user->hasPermission($permission));
        }
    }
}
