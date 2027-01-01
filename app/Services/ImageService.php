<?php

namespace App\Services;

use App\Casts\StoredImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Saves uploaded images as files. The database keeps only the path. */
class ImageService
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** SVG is not allowed, because it can contain scripts. */
    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /** Turn a value from a form into the value that is saved in the database. */
    public function normalize(?string $value, ?int $businessId): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        if (str_starts_with($value, 'data:')) {
            return $this->store($value, $businessId);
        }

        // The form sends back the address it received. Save the path again.
        $base = rtrim(Storage::disk('public')->url(''), '/').'/';

        return str_starts_with($value, $base.StoredImage::FOLDER)
            ? substr($value, strlen($base))
            : $value;
    }

    public function store(string $dataUrl, ?int $businessId): string
    {
        [$bytes, $extension] = $this->decode($dataUrl)
            ?? throw new RuntimeException('The image could not be read.');

        $path = StoredImage::FOLDER.($businessId ?: 'shared').'/'.Str::uuid().'.'.$extension;

        if (! Storage::disk('public')->put($path, $bytes)) {
            throw new RuntimeException('The image could not be saved.');
        }

        return $path;
    }

    /** @return array{0: string, 1: string}|null File content and extension, or null when it is not a valid image. */
    public function decode(string $dataUrl): ?array
    {
        if (preg_match('#\Adata:image/[a-z0-9.+-]+;base64,#i', $dataUrl, $match) !== 1) {
            return null;
        }

        $bytes = base64_decode(substr($dataUrl, strlen($match[0])), true);

        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        // Trust the file content, not the type written by the browser.
        $info = @getimagesizefromstring($bytes);
        $extension = self::TYPES[$info['mime'] ?? ''] ?? null;

        return $extension ? [$bytes, $extension] : null;
    }
}
