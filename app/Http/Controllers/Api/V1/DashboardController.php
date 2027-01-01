<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Services\FinancialService;
use App\Services\PeriodService;
use App\Services\ReportService;
use App\Support\ApiResponse;
use App\Support\CostVisibility;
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

        return ApiResponse::success(CostVisibility::dashboard($service->summary(
            $request->user()->business_id, $data['range'] ?? 'last30', $data['from'] ?? null, $data['to'] ?? null, $this->branch($request, $data)
        ), $request->user()));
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

        return ApiResponse::success(CostVisibility::report($service->overview(
            $request->user()->business_id,
            $data['range'] ?? 'last30',
            $data['from'] ?? null,
            $data['to'] ?? null,
            $this->branch($request, $data),
            $request->routeIs('reports.export')
        ), $request->user()));
    }

    /** The branch that the user asked for, or the only branch where this user may work. */
    private function branch(Request $request, array $data): ?int
    {
        return $request->user()->branchFilter(isset($data['branch_id']) ? (int) $data['branch_id'] : null);
    }

    /** Totals for the cards at the top of the expense page. */
    public function expenseSummary(Request $request, FinancialService $finance)
    {
        $data = $request->validate([
            'range' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        return ApiResponse::success($finance->expenseSummary(
            $request->user()->business_id,
            app(PeriodService::class)->bounds($data['range'] ?? 'thisMonth', $data['from'] ?? null, $data['to'] ?? null),
            $this->branch($request, $data)
        ));
    }
}
