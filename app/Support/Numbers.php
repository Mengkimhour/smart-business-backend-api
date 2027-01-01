<?php

namespace App\Support;

use Illuminate\Support\Collection;

/** PostgreSQL returns sums as text ("12.50"). The page needs numbers, otherwise "+" puts the texts together. */
class Numbers
{
    public static function cast(Collection $rows, string ...$columns): Collection
    {
        return $rows->each(function (object $row) use ($columns) {
            foreach ($columns as $column) {
                $row->{$column} = round((float) $row->{$column}, 3);
            }
        });
    }
}
