<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Chaos\ChaosMonkey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a caller demand a specific failure for one request:
 *
 *   curl -X POST .../pay -H 'X-Chaos: timeout'
 *
 * Only honoured outside production and only when chaos.allow_header is on.
 */
class InjectChaosMode
{
    public function __construct(private readonly ChaosMonkey $chaos) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('chaos.allow_header') || app()->environment('production')) {
            return $next($request);
        }

        $mode = $request->header((string) config('chaos.header', 'X-Chaos'));

        if (is_string($mode) && in_array($mode, [
            ChaosMonkey::MODE_TIMEOUT,
            ChaosMonkey::MODE_FAILURE,
            ChaosMonkey::MODE_LATENCY,
        ], true)) {
            $this->chaos->force($mode);
        }

        return $next($request);
    }
}
