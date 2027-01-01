<?php

namespace App\Providers;

use App\Models\Post;
use App\Support\DemoContext;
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
        // One instance per request: the flag that tells the models to hide Demo Mode data from statistics.
        $this->app->singleton(DemoContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Public demo page: a flood guard, not a fairness tool. Keyed by address AND browser, and generous, so a
        // group of prospects who happen to share one address (or one shared address seen by the origin server)
        // are never locked out in the middle of a presentation.
        RateLimiter::for('demo', fn (Request $request) => Limit::perMinute(300)->by($request->ip() . '|' . sha1((string) $request->userAgent())));

        // The sidebar counters render on every admin/team page, including pages where demo posts are
        // visible, so they leave the demo client out explicitly (->real()) instead of relying on the
        // per-route `demo.exclude` middleware.
        View::composer('layouts.admin', function ($view) {
            if (auth()->check() && auth()->user()->isAdmin()) {
                $view->with('pending_approvals_count', Post::real()->where('status', 'pending_approval')->count());
            }
        });

        View::composer('layouts.team', function ($view) {
            if (auth()->check() && auth()->user()->isTeam()) {
                $userId = auth()->id();
                $view->with('pending_approval_count', Post::real()->where('created_by', $userId)->where('status', 'pending_approval')->count());
                $view->with('changes_requested_count', Post::real()->where('created_by', $userId)->where('status', 'changes_requested')->count());
                $view->with('scheduled_count', Post::real()->where('created_by', $userId)->where('status', 'scheduled')->count());
            }
        });
    }
}
