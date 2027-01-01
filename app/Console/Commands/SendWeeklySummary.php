<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\User;
use App\Notifications\WeeklySummary;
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

    public function handle(PeriodService $periods, FinancialService $finance, NotificationService $notifications): int
    {
        $today = BusinessTime::now();
        $period = $periods->bounds('custom', $today->subDays(7)->toDateString(), $today->subDay()->toDateString());
        $sent = 0;

        foreach (Business::query()->orderBy('id')->get() as $business) {
            if (! $notifications->enabled($business->id, 'notify_reports', false)) {
                continue;
            }

            $summary = new WeeklySummary(
                $business->name, $period, $finance->totals($business->id, $period),
                $finance->expenseSummary($business->id, $period)['total']
            );

            $admins = User::query()->where('business_id', $business->id)->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'super-admin', 'admin']))->get();

            foreach ($admins as $admin) {
                try {
                    $admin->notify($summary);
                    $sent++;
                } catch (Throwable $exception) {
                    // One wrong address must not stop the emails of the others.
                    Log::warning('Weekly report email failed.', ['user_id' => $admin->id, 'message' => $exception->getMessage()]);
                }
            }
        }

        $this->info("Sent {$sent} weekly report(s).");

        return self::SUCCESS;
    }
}
