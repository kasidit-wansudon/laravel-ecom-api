<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('run-the-shop', fn (User $user) => $user->is_admin);

        Route::pattern('item', '[0-9]{1,18}');
        Route::pattern('order', '[0-9]{1,18}');
        Route::pattern('product', '[0-9]{1,18}');
        Route::pattern('variant', '[0-9]{1,18}');

        RateLimiter::for('shop', fn (Request $request) => Limit::perMinute(300)->by($request->user('sanctum')->id ?? $request->ip()));
        RateLimiter::for('accounts', fn (Request $request) => Limit::perMinute(10)->by('accounts:'.$request->ip()));
    }
}
