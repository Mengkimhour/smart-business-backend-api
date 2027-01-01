<?php

namespace App\Console\Commands;

use App\Models\EmailDelivery;
use Illuminate\Console\Command;

/** For emails with an unknown result. Sending again is a decision of a person who looked in the mailbox. */
class ResolveEmail extends Command
{
    protected $signature = 'emails:resolve {id? : Number from the list} {result? : sent or not-sent}';

    protected $description = 'List emails with an unknown result, or write down what really happened';

    public function handle(): int
    {
        $open = EmailDelivery::query()->where('status', 'uncertain');

        if ($this->argument('id') === null) {
            $this->table(['ID', 'Kind', 'Business', 'Tries', 'Started'], $open->orderBy('id')->get()
                ->map(fn ($email) => [$email->id, $email->kind, $email->business_id, $email->attempts, $email->started_at])->all());
            $this->line('Look in the "Sent" folder of the mail account, then run: php artisan emails:resolve ID sent|not-sent');

            return self::SUCCESS;
        }

        $result = $this->argument('result');
        if (! in_array($result, ['sent', 'not-sent'], true)) {
            $this->error('The result is "sent" or "not-sent".');

            return self::INVALID;
        }

        $changed = $open->whereKey((int) $this->argument('id'))->update($result === 'sent'
            ? ['status' => 'sent', 'sent_at' => now(), 'error' => null]
            : ['status' => 'failed']);
        if ($changed === 0) {
            $this->error('There is no email with an unknown result and this number.');

            return self::FAILURE;
        }

        $this->info($result === 'sent' ? 'Saved as sent.' : 'Saved as not sent. "php artisan queue:retry" may send it again now.');

        return self::SUCCESS;
    }
}
