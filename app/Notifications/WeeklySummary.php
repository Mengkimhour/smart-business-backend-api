<?php

namespace App\Notifications;

use App\Jobs\Middleware\HandleMailErrors;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Encrypted in the queue, because it holds the numbers of a business. */
class WeeklySummary extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @param array $totals result of FinancialService::totals() */
    public function __construct(private string $business, private array $period, private array $totals, private float $expenses)
    {
        $this->onQueue('emails');
    }

    public function backoff(): array
    {
        return [15, 60];
    }

    public function middleware(): array
    {
        return [new HandleMailErrors];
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
