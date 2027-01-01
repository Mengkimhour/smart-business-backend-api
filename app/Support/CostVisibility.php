<?php

namespace App\Support;

use App\Models\User;

/**
 * Cost prices, margins and stock values are only for users with the permission "products.cost".
 * For everybody else these fields are removed from the answer, not only hidden on the page.
 */
final class CostVisibility
{
    public static function allowed(?User $user): bool
    {
        return $user !== null && $user->hasPermission('products.cost');
    }

    public static function dashboard(array $data, ?User $user): array
    {
        if (self::allowed($user)) {
            return $data;
        }

        unset($data['kpis']['grossProfit'], $data['kpis']['inventoryValue']);
        $data['topProducts'] = self::without($data['topProducts'], ['profit']);

        return $data;
    }

    public static function report(array $data, ?User $user): array
    {
        if (self::allowed($user)) {
            return $data;
        }

        $data['sales']['series'] = self::without($data['sales']['series'], ['cogs', 'profit']);
        $data['sales']['topProducts'] = self::without($data['sales']['topProducts'], ['profit']);
        $data['profit'] = null;
        $data['inventory'] = self::inventory($data['inventory'], $user);
        // The amounts of the suppliers are costs too.
        $data['purchases']['total'] = null;

        return $data;
    }

    public static function inventory(array $summary, ?User $user): array
    {
        if (self::allowed($user)) {
            return $summary;
        }

        $summary['stockValue'] = null;
        $summary['byCategory'] = self::without($summary['byCategory'], ['value']);

        return $summary;
    }

    /** @param iterable<array|object> $rows */
    private static function without(iterable $rows, array $keys): array
    {
        return collect($rows)->map(fn ($row) => array_diff_key((array) $row, array_flip($keys)))->values()->all();
    }
}
