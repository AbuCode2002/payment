<?php

use App\Http\Middleware\RequirePanelAuth;
use Illuminate\Support\Str;

return [

    'domain' => env('HORIZON_DOMAIN'),

    'path' => env('HORIZON_PATH', 'horizon'),

    'use' => 'default',

    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'),

    // Same gate as the panel: Horizon exposes queue payloads, which carry
    // provider ids and customer data.
    'middleware' => ['web', RequirePanelAuth::class],

    'waits' => [
        'redis:default' => 60,
        'redis:webhooks' => 30,
        'redis:reconciliation' => 120,
    ],

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    'fast_termination' => false,

    'memory_limit' => 128,

    'defaults' => [
        'supervisor-webhooks' => [
            'connection' => 'redis',
            'queue' => ['webhooks'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 5,
            'timeout' => 60,
            'nice' => 0,
        ],

        'supervisor-reconciliation' => [
            'connection' => 'redis',
            'queue' => ['reconciliation', 'default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            // Status probes are cheap but must keep going for a long time —
            // an ambiguous charge is not allowed to stay ambiguous.
            'tries' => 8,
            'timeout' => 120,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-webhooks' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'supervisor-reconciliation' => [
                'maxProcesses' => 4,
            ],
        ],

        'local' => [
            'supervisor-webhooks' => [
                'maxProcesses' => 3,
            ],
            'supervisor-reconciliation' => [
                'maxProcesses' => 2,
            ],
        ],
    ],

];
