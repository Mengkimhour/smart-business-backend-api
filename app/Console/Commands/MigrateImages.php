<?php

namespace App\Console\Commands;

use App\Services\ImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Moves images that are saved as base64 text in the database to files.
 * The original text is first written to storage/app/image-backup.
 */
class MigrateImages extends Command
{
    protected $signature = 'images:migrate {--dry-run : Only show what would change}';

    protected $description = 'Move base64 images from the database to image files';

    private const COLUMNS = [
        'products' => ['image', 'business_id'],
        'brands' => ['logo', 'business_id'],
        'users' => ['avatar', 'business_id'],
        'businesses' => ['logo', 'id'],
    ];

    public function handle(ImageService $images): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $folder = 'image-backup/'.now()->format('Ymd-His');
        $moved = $failed = 0;
        $bytes = 0;

        foreach (self::COLUMNS as $table => [$column, $businessColumn]) {
            DB::table($table)->select('id', $businessColumn)->where($column, 'like', 'data:%')->orderBy('id')
                ->chunkById(50, function ($rows) use ($table, $column, $businessColumn, $images, $dryRun, $folder, &$moved, &$failed, &$bytes) {
                    foreach ($rows as $row) {
                        $value = (string) DB::table($table)->where('id', $row->id)->value($column);
                        $bytes += strlen($value);

                        if ($images->decode($value) === null) {
                            $this->warn("{$table} #{$row->id}: the image is not valid. It was not changed.");
                            $failed++;

                            continue;
                        }

                        if (! $dryRun) {
                            Storage::disk('local')->put("{$folder}/{$table}-{$row->id}.txt", $value);
                            $path = $images->store($value, (int) $row->{$businessColumn});
                            DB::table($table)->where('id', $row->id)->where($column, $value)->update([$column => $path]);
                        }

                        $moved++;
                    }
                });
        }

        $size = round($bytes / 1024 / 1024, 2);
        $this->info($dryRun
            ? "{$moved} image(s), {$size} MB of text, would be moved. Nothing was changed."
            : "{$moved} image(s), {$size} MB of text, were moved. Backup: storage/app/{$folder}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
