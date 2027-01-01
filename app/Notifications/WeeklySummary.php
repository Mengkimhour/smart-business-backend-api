<?php

namespace App\Notifications;

use App\Exceptions\EmailFailed;
use App\Jobs\Middleware\HandleMailErrors;
use App\Jobs\Middleware\SendEmailOnce;
use App\Services\EmailDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/** Encrypted in the queue, because it holds the numbers of a business. */
class WeeklySummary extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  array  $totals  result of FinancialService::totals()
     * @param  string  $operation  one name per business, person and week, so a second run sends nothing
     */
    public function __construct(private string $business, private array $period, private array $totals, private float $expenses, private string $operation, private ?int $businessId = null)
    {
        $this->onQueue('emails');
    }

    public function backoff(): array
    {
        return [15, 60];
    }

    public function middleware(): array
    {
        return [new HandleMailErrors, new SendEmailOnce($this->operation, 'weekly_summary', $this->businessId)];
    }

    public function failed(?Throwable $e): void
    {
        app(EmailDeliveryService::class)->gaveUp($this->operation, $e ? EmailFailed::from($e)->reason : 'other');
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $money = fn (float $amount) => number_format($amount, 2).' USD';

        return (new MailMessage)
            ->subject("{$this->business}: weekly report {$this->period['from']} - {$this->period['to']}")
            ->greeting("Weekly report of {$this->business}")
            ->line("Days: {$this->period['from']} to {$this->period['to']}")
            ->line('Orders: '.$this->totals['orders'])
            ->line('Revenue (without tax): '.$money($this->totals['revenue']))
            ->line('Refunds: '.$money($this->totals['refunds']))
            ->line('Gross profit: '.$money($this->totals['grossProfit']))
            ->line('Expenses: '.$money($this->expenses))
            ->line('Net profit: '.$money(round($this->totals['grossProfit'] - $this->expenses, 2)))
            ->action('Open reports', config('app.frontend_url').'/#/reports');
    }
}
