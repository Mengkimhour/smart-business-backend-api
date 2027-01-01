<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Sale;

/** Creates notifications. It respects the notification settings of the business. */
class NotificationService
{
    /** Notify once when the stock falls to the reorder level, and once when it reaches 0. */
    public function stockChanged(Product $product, string $before, string $after, ?Branch $branch = null): void
    {
        $level = number_format((float) $product->reorder_level, 3, '.', '');
        $isOut = bccomp($after, '0', 3) <= 0;

        $crossed = $isOut
            ? bccomp($before, '0', 3) > 0
            : bccomp($after, $level, 3) <= 0 && bccomp($before, $level, 3) > 0;

        if (! $crossed || ! $this->enabled($product->business_id, 'notify_low_stock', true)) {
            return;
        }

        $where = $branch ? " at {$branch->name}" : '';
        $left = rtrim(rtrim($after, '0'), '.');

        $this->create($product->business_id, $isOut ? 'danger' : 'warning',
            ($isOut ? 'Out of stock: ' : 'Low stock: ').$product->name,
            $isOut
                ? "Stock reached 0{$where}. Consider creating a purchase order."
                : "Only {$left} units left{$where} (reorder at ".(float) $product->reorder_level.').',
            '/inventory');
    }

    public function newOrder(Sale $sale): void
    {
        if ($this->enabled($sale->business_id, 'notify_orders', true)) {
            $this->create($sale->business_id, 'info', "New order {$sale->number}",
                'Total '.number_format((float) $sale->total, 2)." USD, {$sale->payment_status}.", '/orders');
        }
    }

    /** Always sent, because money is involved. */
    public function paymentNeedsReview(Sale $sale, string $reason): void
    {
        $this->create($sale->business_id, 'danger', "Check QR payment of {$sale->number}", $reason, '/orders?payment_review=1');
    }

    public function enabled(int $businessId, string $setting, bool $default): bool
    {
        $settings = Business::query()->whereKey($businessId)->value('notification_settings') ?? [];

        return (bool) ($settings[$setting] ?? $default);
    }

    public function create(int $businessId, string $type, string $title, string $message, string $link): void
    {
        Notification::create([
            'business_id' => $businessId, 'type' => $type, 'title' => $title, 'message' => $message, 'link' => $link,
        ]);
    }
}
