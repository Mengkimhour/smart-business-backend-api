<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;

/** Records who changed money, access rights and stock-critical data. */
class ActivityLogger
{
    public static function record(string $action, ?Model $subject = null, array $properties = [], ?int $businessId = null): void
    {
        $user = auth('sanctum')->user() ?? auth()->user();

        ActivityLog::create([
            'business_id' => $businessId ?? $subject?->getAttribute('business_id') ?? $user?->business_id,
            'user_id' => $user?->id,
            'action' => $action,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'properties' => $properties ?: null,
            'ip' => request()?->ip(),
        ]);
    }
}
