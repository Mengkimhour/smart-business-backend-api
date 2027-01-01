<?php

namespace App\Casts;

use App\Models\Business;
use App\Services\ImageService;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Image columns hold a file path such as "images/1/ab12.jpg". The API returns
 * the full address. Web addresses and old base64 values are returned as they are.
 */
class StoredImage implements CastsAttributes
{
    public const FOLDER = 'images/';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::url($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        // Business has no business_id: its own ID is used.
        // A new record gets its business only when it is saved, so the signed-in user is used.
        $businessId = $attributes['business_id']
            ?? ($model instanceof Business ? $model->getKey() : auth('sanctum')->user()?->business_id);

        return app(ImageService::class)->normalize($value, $businessId ? (int) $businessId : null);
    }

    public static function url(?string $value): ?string
    {
        return $value !== null && str_starts_with($value, self::FOLDER)
            ? Storage::disk('public')->url($value)
            : $value;
    }
}
