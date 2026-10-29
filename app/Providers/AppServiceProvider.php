<?php

namespace App\Providers;

use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Repository bindings
        $this->app->bind(
            \App\Modules\Agency\Repositories\AgencyRepository::class,
            fn() => new \App\Modules\Agency\Repositories\AgencyRepository(new \App\Models\Agency())
        );
        $this->app->bind(
            \App\Modules\Vehicle\Repositories\VehicleRepository::class,
            fn() => new \App\Modules\Vehicle\Repositories\VehicleRepository(new \App\Models\Vehicle())
        );
        $this->app->bind(
            \App\Modules\Client\Repositories\ClientRepository::class,
            fn() => new \App\Modules\Client\Repositories\ClientRepository(new \App\Models\Client())
        );
        $this->app->bind(
            \App\Modules\Reservation\Repositories\ReservationRepository::class,
            fn() => new \App\Modules\Reservation\Repositories\ReservationRepository(new \App\Models\Reservation())
        );
        $this->app->bind(
            \App\Modules\User\Repositories\UserRepository::class,
            fn() => new \App\Modules\User\Repositories\UserRepository(new \App\Models\User())
        );
        $this->app->bind(
            \App\Modules\Insurance\Repositories\InsuranceRepository::class,
            fn() => new \App\Modules\Insurance\Repositories\InsuranceRepository(new \App\Models\Insurance())
        );
        $this->app->bind(
            \App\Modules\Maintenance\Repositories\MaintenanceRepository::class,
            fn() => new \App\Modules\Maintenance\Repositories\MaintenanceRepository(new \App\Models\Maintenance())
        );
        $this->app->bind(
            \App\Modules\TechnicalInspection\Repositories\TechnicalInspectionRepository::class,
            fn() => new \App\Modules\TechnicalInspection\Repositories\TechnicalInspectionRepository(new \App\Models\TechnicalInspection())
        );
        $this->app->bind(
            \App\Modules\Vignette\Repositories\VignetteRepository::class,
            fn() => new \App\Modules\Vignette\Repositories\VignetteRepository(new \App\Models\Vignette())
        );
        $this->app->bind(
            \App\Modules\Billing\Repositories\BillingRepository::class,
            fn() => new \App\Modules\Billing\Repositories\BillingRepository(new \App\Models\BillingDocument())
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register custom artisan commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                \App\Modules\Notification\Commands\SendScheduledAlerts::class,
                \App\Modules\Website\Commands\ExpireWebReservations::class,
            ]);
        }

        // This is an API-only app with no "login" web route. Without this,
        // an unauthenticated request that doesn't explicitly ask for JSON
        // (no Accept: application/json header) makes the auth middleware
        // try to redirect to route('login'), which throws a confusing
        // RouteNotFoundException instead of a clean 401.
        \Illuminate\Auth\Middleware\Authenticate::redirectUsing(fn () => null);

        $this->configureWebsiteRateLimits();
    }

    /**
     * Public website endpoints, limited per visitor IP (the real one forwarded
     * by the website server, see WebsiteClient::ip()).
     */
    private function configureWebsiteRateLimits(): void
    {
        RateLimiter::for('website-public', fn (Request $request) =>
            Limit::perMinute(config('website.rate_limits.public'))->by('website-public:' . WebsiteClient::ip($request)));

        RateLimiter::for('website-submit', fn (Request $request) => [
            Limit::perMinute(config('website.rate_limits.submit_per_minute'))->by('website-submit:' . WebsiteClient::ip($request)),
            Limit::perDay(config('website.rate_limits.submit_per_day'))->by('website-submit-day:' . WebsiteClient::ip($request)),
        ]);
    }
}
