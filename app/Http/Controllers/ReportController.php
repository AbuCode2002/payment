<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Reporting\RevenueReport;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function __construct(private readonly RevenueReport $report) {}

    /** GET /api/reports/revenue?from=&to=&currency= */
    public function revenue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in(config('payments.supported_currencies'))],
        ]);

        $to = isset($data['to']) ? Carbon::parse((string) $data['to']) : Carbon::now();
        $from = isset($data['from']) ? Carbon::parse((string) $data['from']) : $to->copy()->subDays(30);

        return response()->json($this->report->build($from, $to, $data['currency'] ?? null));
    }
}
