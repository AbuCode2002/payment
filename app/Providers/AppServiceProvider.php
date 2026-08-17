<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Fail loudly on a typo'd column or an attribute that was never loaded,
        // rather than silently writing nothing and reading null.
        //
        // Deliberately NOT preventLazyLoading(): the payment services walk
        // order -> payments -> refunds on single records all the time, where
        // lazy loading is the right call, not an N+1.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());

        DB::whenQueryingForLongerThan(2000, function ($connection, $event) {
            logger()->channel('payments')->warning('db.slow_query', [
                'sql' => $event->sql,
                'time_ms' => $event->time,
            ]);
        });
    }
}
