<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adopts an inbound trace id, or mints one, and echoes it back on the response.
 *
 * Every audit row and log line produced while handling the request carries it,
 * and queued jobs are given it explicitly — so "show me everything that
 * happened to this payment attempt" is one grep, not an archaeology project.
 */
class AssignCorrelationId
{
    public function __construct(private readonly CorrelationId $correlationId) {}

    public function handle(Request $request, Closure $next): Response
    {
        $inbound = $request->header('X-Correlation-Id');

        if (is_string($inbound) && $inbound !== '') {
            $this->correlationId->set(substr($inbound, 0, 64));
        }

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $this->correlationId->get());

        return $response;
    }
}
