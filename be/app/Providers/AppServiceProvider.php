<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        Model::unguard();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register Model Observers
        \App\Models\Project::observe(\App\Observers\ProjectObserver::class);
        \App\Models\ProjectTask::observe(\App\Observers\ProjectTaskObserver::class);
        \App\Models\Defect::observe(\App\Observers\DefectObserver::class);
        \App\Models\Cost::observe(\App\Observers\CostObserver::class);
        \App\Models\AcceptanceStage::observe(\App\Observers\AcceptanceStageObserver::class);
        \App\Models\ChangeRequest::observe(\App\Observers\ChangeRequestObserver::class);
        \App\Models\ProjectPersonnel::observe(\App\Observers\ProjectPersonnelObserver::class);
        \App\Models\AdditionalCost::observe(\App\Observers\AdditionalCostObserver::class);
        \App\Models\SubcontractorPayment::observe(\App\Observers\SubcontractorPaymentObserver::class);

        $this->bootRoute();
    }

    public function bootRoute(): void
    {
        // Increased rate limit for mobile app usage
        // 120 requests per minute per user (2 requests per second)
        // For unauthenticated requests, use IP-based limiting (60 per minute)
        RateLimiter::for('api', function (Request $request) {
            if ($request->user()) {
                // Authenticated users: 1000 requests per minute
                return Limit::perMinute(1000)->by($request->user()->id);
            }
            // Unauthenticated: 600 requests per minute per IP
            return Limit::perMinute(600)->by($request->ip());
        });

        RateLimiter::for('mcp', function (Request $request) {
            $limit = (int) config('mcp.rate_limit', 60);

            return Limit::perMinute($limit)->by((string) ($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('mcp-oauth', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('zalo-bot', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
    }
}
