<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\CorrelationId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Catch "accessing a relation that was never loaded" and lazily-assigned
        // attributes in development instead of in production.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Money is integers; a float sneaking through a raw query is a bug we
        // want to hear about immediately.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        if ($this->app->runningInConsole() === false && Request::hasHeader('X-Correlation-Id')) {
            // Lets a caller (or an upstream service) thread its own trace id
            // through our payment logs.
            $this->app->make(CorrelationId::class)->set((string) Request::header('X-Correlation-Id'));
        }

        DB::whenQueryingForLongerThan(2000, function ($connection, $event) {
            logger()->channel('payments')->warning('db.slow_query', [
                'sql' => $event->sql,
                'time_ms' => $event->time,
            ]);
        });
    }
}
