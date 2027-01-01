<?php

namespace App\Rules;

use App\Casts\StoredImage;
use App\Services\ImageService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Storage;

/** An uploaded image (data URL) or the web address of an image. */
class ImageValue implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The image is not valid.');
        } elseif (str_starts_with($value, 'data:')) {
            if (app(ImageService::class)->decode($value) === null) {
                $fail('The image must be a JPG, PNG, WebP or GIF file of at most 2 MB.');
            }
        } elseif (str_starts_with($value, Storage::disk('public')->url(StoredImage::FOLDER))) {
            return; // The form sent back the address of the saved image.
        } elseif (preg_match('#\Ahttps?://#i', $value) !== 1 || strlen($value) > 2000) {
            $fail('The image is not valid.');
        }
    }
}
