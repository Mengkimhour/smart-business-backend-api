<?php

namespace App\Support;

/** Case-insensitive search for PostgreSQL. */
final class Search
{
    /** Build an ILIKE pattern. "%", "_" and "\" typed by the user are normal characters. */
    public static function pattern(string $term): string
    {
        return '%'.addcslashes(trim($term), '\\%_').'%';
    }

    /** @param array<int, string> $columns */
    public static function apply($query, array $columns, string $term): void
    {
        $pattern = self::pattern($term);

        $query->where(function ($where) use ($columns, $pattern) {
            foreach ($columns as $column) {
                $where->orWhere($column, 'ilike', $pattern);
            }
        });
    }
}
