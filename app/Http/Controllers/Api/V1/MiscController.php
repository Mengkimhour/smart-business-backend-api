<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Sale;
use App\Support\ApiResponse;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Notifications, global search across products/customers/orders. */
class MiscController extends Controller
{
    /** List recent notifications for the authenticated user. "read" is different for each user. */
    public function notifications(Request $request)
    {
        $userId = $request->user()->id;
        $visible = $this->visible($userId);

        $list = (clone $visible)
            ->leftJoin('notification_reads AS r', fn ($join) => $join
                ->on('r.notification_id', '=', 'notifications.id')->where('r.user_id', $userId))
            ->select('notifications.*')->selectRaw('r.read_at AS user_read_at')
            ->orderByDesc('notifications.created_at')->orderByDesc('notifications.id')->limit(30)->get()
            ->map(fn ($n) => [
                'id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'message' => $n->message, 'link' => $n->link,
                'read' => $n->read_at !== null || $n->user_read_at !== null, 'created_at' => $n->created_at,
            ]);

        return ApiResponse::success($list);
    }

    /** Mark the given notifications as read, or all of them with {"all": true}. Other users are not affected. */
    public function markRead(Request $request)
    {
        $data = $request->validate([
            'all' => ['sometimes', 'accepted'],
            'ids' => ['required_without:all', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ]);
        $ids = isset($data['all']) ? null : $data['ids'];

        $userId = $request->user()->id;

        // A personal notification has one owner, so its own column is enough.
        Notification::query()->where('user_id', $userId)->whereNull('read_at')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->update(['read_at' => now()]);

        $this->visible($userId)
            ->when($ids !== null, fn ($q) => $q->whereIn('notifications.id', $ids))
            ->whereNull('notifications.read_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('notification_reads AS r')
                ->whereColumn('r.notification_id', 'notifications.id')->where('r.user_id', $userId))
            ->pluck('notifications.id')
            ->chunk(500)
            ->each(fn ($chunk) => DB::table('notification_reads')->insertOrIgnore(
                $chunk->map(fn ($id) => ['notification_id' => $id, 'user_id' => $userId, 'read_at' => now()])->all()
            ));

        return $this->notifications($request);
    }

    /** Notifications for everyone in the business, and the personal ones of this user. */
    private function visible(int $userId)
    {
        $branch = request()->user()->branchLimit();

        return Notification::query()->where(
            fn ($q) => $q->whereNull('notifications.user_id')->orWhere('notifications.user_id', $userId)
        )->when($branch !== null, fn ($q) => $q->where(
            fn ($w) => $w->whereNull('notifications.branch_id')->orWhere('notifications.branch_id', $branch)
        ));
    }

    /** Global search across products, customers, and orders. Capital letters do not matter. */
    public function search(Request $request)
    {
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'min:1', 'max:80']])['q']);
        $user = $request->user();

        $find = function (string $permission, $query, array $searchIn, int $limit, array $columns) use ($q, $user) {
            if (! $user->hasPermission($permission)) {
                return [];
            }

            Search::apply($query, $searchIn, $q);

            return $query->orderBy($searchIn[0])->limit($limit)->get($columns);
        };

        return ApiResponse::success([
            'products' => $find('products.view', Product::query(), ['name', 'sku', 'barcode'], 5, ['id', 'name', 'sku']),
            'customers' => $find('customers.view', Customer::query(), ['name', 'phone', 'email'], 4, ['id', 'name', 'phone']),
            'orders' => $find('orders.view', Sale::query(), ['number'], 4, ['id', 'number', 'status']),
        ]);
    }

    /**
     * Active branches for the branch menus. Names only. Staff of one branch get only that branch.
     * With ?all=1, users who may move stock get every branch, because they can send stock to all of them.
     */
    public function branches(Request $request)
    {
        $user = $request->user();
        $limit = $request->boolean('all') && $user->hasPermission('inventory.transfer') ? null : $user->branchLimit();

        return ApiResponse::success(
            Branch::query()->where('status', 'active')
                ->when($limit !== null, fn ($q) => $q->whereKey($limit))
                ->orderBy('name')->get(['id', 'name', 'code'])
        );
    }
}
