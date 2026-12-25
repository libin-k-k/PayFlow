<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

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
        $this->refuseWeakProductionCredentials();

        Passport::tokensExpireIn(now()->addDays(7));
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::personalAccessTokensExpireIn(now()->addDays(7));

        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Super Admin bypasses all authorization and Spatie permission checks.
        Gate::before(function ($user, string $ability): ?bool {
            return $user instanceof User && $user->hasRole('super_admin', 'api') ? true : null;
        });
    }

    private function refuseWeakProductionCredentials(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        // Image builds run package discovery without a database password.
        // Runtime containers always inject DB_PASSWORD from Compose.
        if ($this->app->runningInConsole() && ! filled(env('DB_PASSWORD'))) {
            return;
        }

        $password = (string) config('database.connections.'.config('database.default').'.password');
        $weak = ['', 'secret', 'rootsecret', 'password', 'root', 'payflow'];
        if (strlen($password) < 12 || in_array(strtolower($password), $weak, true)) {
            throw new \RuntimeException('Production database password is missing or too weak.');
        }

        $redisPassword = (string) config('database.redis.default.password');
        if (strlen($redisPassword) < 12 || in_array(strtolower($redisPassword), ['', 'null', 'secret', 'password', 'redis'], true)) {
            throw new \RuntimeException('Production Redis password is missing or too weak.');
        }
    }
}
