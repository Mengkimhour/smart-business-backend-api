<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\User;
use App\Notifications\WeeklySummary;
use App\Services\EmailDeliveryService;
use App\Services\FinancialService;
use App\Services\NotificationService;
use App\Services\PeriodService;
use App\Support\BusinessTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendWeeklySummary extends Command
{
    protected $signature = 'reports:weekly-summary';

    protected $description = 'Email the numbers of the last 7 full days to the admins of each business that asked for it';

    public function handle(PeriodService $periods, FinancialService $finance, NotificationService $notifications, EmailDeliveryService $deliveries): int
    {
        $today = BusinessTime::now();
        $period = $periods->bounds('custom', $today->subDays(7)->toDateString(), $today->subDay()->toDateString());
        $queued = 0;

        foreach (Business::query()->orderBy('id')->get() as $business) {
            if (! $notifications->enabled($business->id, 'notify_reports', false)) {
                continue;
            }

            $totals = $finance->totals($business->id, $period);
            $expenses = $finance->expenseSummary($business->id, $period)['total'];

            $admins = User::query()->where('business_id', $business->id)->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'super-admin', 'admin']))->get();

            foreach ($admins as $admin) {
                $operation = "weekly-{$business->id}-{$period['from']}-{$admin->id}";
                try {
                    if ($deliveries->isQueuedOrSent($operation)) {
                        continue;
                    }
                    $deliveries->queued($operation, 'weekly_summary', $business->id);
                    $admin->notify(new WeeklySummary($business->name, $period, $totals, $expenses, $operation, $business->id));
                    $queued++;
                } catch (Throwable $exception) {
                    $deliveries->gaveUp($operation, 'other');
                    // One problem must not stop the reports of the others.
                    Log::warning('Weekly report was not queued.', ['user_id' => $admin->id, 'message' => $exception->getMessage()]);
                }
            }
        }

        $this->info("Queued {$queued} weekly report(s). The queue worker sends them.");

        return self::SUCCESS;
    }
}
