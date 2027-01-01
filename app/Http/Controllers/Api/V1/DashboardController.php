<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Services\FinancialService;
use App\Services\PeriodService;
use App\Services\ReportService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Dashboard KPIs and analytics reports. */
class DashboardController extends Controller
{
    public function summary(Request $request, DashboardService $service)
    {
        $data = $request->validate([
            'range' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where(
                    'business_id',
                    $request->user()->business_id
                ),
            ],
        ]);

        return ApiResponse::success($service->summary($request->user()->business_id, $data['range'] ?? 'last30', $data['from'] ?? null, $data['to'] ?? null, $data['branch_id'] ?? null));
    }

    public function reports(Request $request, ReportService $service)
    {
        $data = $request->validate([
            'range' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('business_id', $request->user()->business_id),
            ],
        ]);

        return ApiResponse::success($service->overview(
            $request->user()->business_id,
            $data['range'] ?? 'last30',
            $data['from'] ?? null,
            $data['to'] ?? null,
            isset($data['branch_id']) ? (int) $data['branch_id'] : null,
            $request->routeIs('reports.export')
        ));
    }

    /** Totals for the cards at the top of the expense page. */
    public function expenseSummary(Request $request, FinancialService $finance)
    {
        $data = $request->validate([
            'range' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return ApiResponse::success($finance->expenseSummary(
            $request->user()->business_id,
            app(PeriodService::class)->bounds($data['range'] ?? 'thisMonth', $data['from'] ?? null, $data['to'] ?? null)
        ));
    }
}
