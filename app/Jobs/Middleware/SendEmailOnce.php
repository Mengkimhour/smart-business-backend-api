<?php

namespace App\Jobs\Middleware;

use App\Services\EmailDeliveryService;
use Closure;

/** For queued notifications, where the job itself belongs to Laravel. */
class SendEmailOnce
{
    public function __construct(private string $operation, private string $kind, private ?int $businessId) {}

    public function handle(object $job, Closure $next): void
    {
        app(EmailDeliveryService::class)->once($this->operation, $this->kind, $this->businessId, fn () => $next($job));
    }
}
