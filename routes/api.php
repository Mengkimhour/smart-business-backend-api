<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\InventoryTransferController;
use App\Http\Controllers\Api\V1\MiscController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PosController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\RefundController;
use App\Http\Controllers\Api\V1\ResourceController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Auth\GoogleAccountController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Models\Permission;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// 18 digits always fit into a PostgreSQL bigint. A longer ID is a page that does not exist (404).
$id = '[0-9]{1,18}';

Route::prefix('v1')->group(function () use ($id) {

    // Password reset landing route.
    Route::get(
        'password/reset/{token}',
        // Links from older emails: send the user to the reset page of the web app.
        fn (Request $request, string $token) => redirect()->away(
            config('app.frontend_url').'/#/reset-password?token='.urlencode($token)
            .'&email='.urlencode((string) $request->query('email', ''))
        )
    )->name('password.reset');

    // Health check.
    Route::get(
        'health',
        fn () => ApiResponse::success([
            'service' => config('app.name'),
            'status' => 'ok',
            'version' => '1.0.0',
        ])
    );

    // Public settings.
    Route::get(
        'settings/public',
        [SettingsController::class, 'publicSettings']
    );

    // Authentication routes.
    Route::prefix('auth')
        ->middleware('throttle:'.config('sbs.sign_in_requests_per_minute').',1')
        ->group(function () {
            Route::post('login', [AuthController::class, 'login']);
            Route::post('register', [AuthController::class, 'register']);
            Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
            Route::post('reset-password', [AuthController::class, 'resetPassword']);
        });

    // One Google sign-in needs up to four requests, and a whole shop can share one address. No password
    // can be guessed here, so this has its own, higher limit. The last word gives it an own counter.
    Route::prefix('auth')
        ->middleware('throttle:60,1,google')
        ->group(function () {
            Route::post('invitations/preview', [AuthController::class, 'previewInvitation']);

            Route::match(
                ['get', 'post'],
                'google/redirect',
                [GoogleAuthController::class, 'redirect']
            );

            Route::get(
                'google/callback',
                [GoogleAuthController::class, 'callback']
            );

            Route::post(
                'google/exchange',
                [GoogleAuthController::class, 'exchange']
            );
        });

    // Authenticated API routes.
    Route::middleware([
        'auth:sanctum',
        'active',
        'load.perms',
        'throttle:api',
        'writes:90',
        'fresh.reports',
    ])->group(function () use ($id) {

        // User authentication and profile.
        Route::prefix('auth')->group(function () use ($id) {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
            Route::put('profile', [AuthController::class, 'updateProfile']);

            Route::post(
                'change-password',
                [AuthController::class, 'changePassword']
            );

            // Connect the own Google account. The password is checked, so few tries are allowed.
            Route::middleware('throttle:10,1,google-link')->group(function () {
                Route::post('google/link/start', [GoogleAccountController::class, 'start']);
                Route::post('google/link', [GoogleAccountController::class, 'confirm']);
                Route::delete('google/link', [GoogleAccountController::class, 'disconnect']);
            });

            Route::post(
                'invitations',
                [AuthController::class, 'createInvitation']
            );

            Route::get(
                'invitations',
                [AuthController::class, 'listInvitations']
            );

            // Small and fast: a page asks this while an email is on its way.
            Route::get(
                'invitations/email-status',
                [AuthController::class, 'invitationEmailStatus']
            );

            Route::post(
                'invitations/{id}/resend',
                [AuthController::class, 'resendInvitation']
            )->where('id', $id);

            Route::delete(
                'invitations/{id}',
                [AuthController::class, 'revokeInvitation']
            )->where('id', $id);
        });

        // Dashboard.
        Route::get(
            'dashboard',
            [DashboardController::class, 'summary']
        )->middleware('permission:dashboard.view');

        // Reports.
        Route::get(
            'reports/overview',
            [DashboardController::class, 'reports']
        )->middleware('permission:reports.view');

        // Same data as the report page, for the CSV files.
        Route::get(
            'reports/export',
            [DashboardController::class, 'reports']
        )->middleware('permission:reports.export')->name('reports.export');

        // Data that every signed-in user needs.
        Route::get('settings/context', [SettingsController::class, 'context']);
        Route::get('branches/options', [MiscController::class, 'branches']);

        Route::get(
            'expenses/summary',
            [DashboardController::class, 'expenseSummary']
        )->middleware('permission:expenses.view');

        foreach (['products', 'customers'] as $resource) {
            Route::get("$resource/export", [ResourceController::class, 'export'])
                ->middleware("permission:$resource.export")
                ->defaults('resource', $resource);
        }

        // Standard CRUD resources.
        $resources = [
            'products',
            'categories',
            'brands',
            'suppliers',
            'customers',
            'branches',
            'expenses',
            'users',
            'roles',
        ];

        foreach ($resources as $resource) {
            Route::get(
                $resource,
                [ResourceController::class, 'index']
            )
                ->middleware("permission:$resource.view")
                ->defaults('resource', $resource);

            Route::get(
                "$resource/{id}",
                [ResourceController::class, 'show']
            )
                ->middleware("permission:$resource.view")
                ->defaults('resource', $resource)
                ->where('id', $id);

            Route::post(
                $resource,
                [ResourceController::class, 'store']
            )
                ->middleware("permission:$resource.create")
                ->defaults('resource', $resource);

            Route::put(
                "$resource/{id}",
                [ResourceController::class, 'update']
            )
                ->middleware("permission:$resource.update")
                ->defaults('resource', $resource)
                ->where('id', $id);

            Route::delete(
                "$resource/{id}",
                [ResourceController::class, 'destroy']
            )
                ->middleware("permission:$resource.delete")
                ->defaults('resource', $resource)
                ->where('id', $id);

            Route::post(
                "$resource/bulk-delete",
                [ResourceController::class, 'bulkDestroy']
            )
                ->middleware("permission:$resource.delete")
                ->defaults('resource', $resource);
        }

        // Permissions.
        Route::get(
            'permissions',
            fn () => ApiResponse::success(
                Permission::select(
                    'id',
                    'name',
                    'group',
                    'ability'
                )->orderBy('id')->get()
            )
        )->middleware('permission:roles.view');

        // POS checkout.
        Route::post(
            'pos/checkout',
            [PosController::class, 'checkout']
        )->middleware('permission:sales.create');

        // A manager allows one sale above the limits of the cashier. Few tries, because it checks a password.
        Route::post('pos/approvals', [PosController::class, 'approve'])
            ->middleware(['permission:sales.create', 'throttle:10,1,approval']);

        // Cancellations. Who may cancel a paid order is checked in OrderCancellationService.
        Route::post('orders/{id}/cancel', [PosController::class, 'cancel'])
            ->middleware('permission:orders.update,orders.cancel')->where('id', $id);
        Route::post('orders/{id}/cancellation-requests', [PosController::class, 'requestCancellation'])
            ->middleware('permission:orders.update,sales.create')->where('id', $id);
        Route::get('cancellation-requests', [PosController::class, 'cancellationRequests'])
            ->middleware('permission:orders.view');
        Route::post('cancellation-requests/{id}/{decision}', [PosController::class, 'decideCancellation'])
            ->middleware('permission:orders.cancel')->where('id', $id)->whereIn('decision', ['approve', 'reject']);

        // Orders.
        Route::get(
            'orders',
            [PosController::class, 'index']
        )->middleware('permission:orders.view,sales.view');

        Route::get(
            'orders/{id}',
            [PosController::class, 'show']
        )
            ->middleware('permission:orders.view,sales.view')
            ->where('id', $id);

        Route::patch(
            'orders/{id}',
            [PosController::class, 'update']
        )
            ->middleware('permission:orders.update')
            ->where('id', $id);

        Route::delete(
            'orders/{id}',
            [PosController::class, 'destroy']
        )
            ->middleware('permission:orders.delete')
            ->where('id', $id);

        Route::post(
            'orders/{id}/mark-paid',
            [PosController::class, 'markPaid']
        )
            ->middleware('permission:orders.approve')
            ->where('id', $id);

        // Refunds.
        Route::get(
            'orders/{id}/refund-options',
            [RefundController::class, 'options']
        )
            ->middleware('permission:refunds.create')
            ->where('id', $id);

        Route::post(
            'orders/{id}/refunds',
            [RefundController::class, 'store']
        )
            ->middleware('permission:refunds.create')
            ->where('id', $id);

        Route::get(
            'refunds',
            [RefundController::class, 'index']
        )->middleware('permission:refunds.view');

        Route::get(
            'refunds/{id}',
            [RefundController::class, 'show']
        )
            ->middleware('permission:refunds.view')
            ->where('id', $id);

        Route::post(
            'refunds/{id}/confirm',
            [RefundController::class, 'confirm']
        )
            ->middleware('permission:refunds.approve')
            ->where('id', $id);

        Route::post(
            'orders/bulk-delete',
            [PosController::class, 'bulkDestroy']
        )->middleware('permission:orders.delete');

        // Purchases.
        Route::get(
            'purchases',
            [PurchaseController::class, 'index']
        )->middleware('permission:purchases.view');

        Route::get(
            'purchases/{id}',
            [PurchaseController::class, 'show']
        )
            ->middleware('permission:purchases.view')
            ->where('id', $id);

        Route::post(
            'purchases',
            [PurchaseController::class, 'store']
        )->middleware('permission:purchases.create');

        Route::put(
            'purchases/{id}',
            [PurchaseController::class, 'update']
        )
            ->middleware('permission:purchases.update')
            ->where('id', $id);

        Route::post(
            'purchases/{id}/cancel',
            [PurchaseController::class, 'cancel']
        )
            ->middleware('permission:purchases.update')
            ->where('id', $id);

        Route::post(
            'purchases/{id}/payments',
            [PurchaseController::class, 'pay']
        )
            ->middleware('permission:purchases.approve,payments.approve')
            ->where('id', $id);

        Route::post(
            'purchases/bulk-delete',
            [PurchaseController::class, 'bulkDestroy']
        )->middleware('permission:purchases.delete');

        Route::post(
            'purchases/{id}/receive',
            [PurchaseController::class, 'receive']
        )
            ->middleware('permission:purchases.update')
            ->where('id', $id);

        Route::delete(
            'purchases/{id}',
            [PurchaseController::class, 'destroy']
        )
            ->middleware('permission:purchases.delete')
            ->where('id', $id);

        // Inventory.
        Route::get(
            'inventory/movements',
            [InventoryController::class, 'movements']
        )->middleware('permission:inventory.view');

        Route::get(
            'inventory/summary',
            [InventoryController::class, 'summary']
        )->middleware('permission:inventory.view');

        Route::get(
            'inventory/low-stock',
            [InventoryController::class, 'lowStock']
        )->middleware('permission:inventory.view');

        // Warehouse-to-Warehouse Inventory Transfers.
        Route::get(
            'inventory/transfers',
            [InventoryTransferController::class, 'index']
        )->middleware('permission:inventory.view');

        Route::get(
            'inventory/transfers/{id}',
            [InventoryTransferController::class, 'show']
        )
            ->middleware('permission:inventory.view')
            ->where('id', $id);

        Route::post(
            'inventory/transfers',
            [InventoryTransferController::class, 'store']
        )->middleware('permission:inventory.transfer');

        // Inventory adjustments.
        Route::post(
            'inventory/adjust',
            [InventoryController::class, 'adjust']
        )->middleware('permission:inventory.adjust');

        // Payment records.
        Route::get(
            'payments',
            [PaymentController::class, 'index']
        )->middleware('permission:payments.view');

        Route::get(
            'payments/{id}',
            [PaymentController::class, 'show']
        )
            ->middleware('permission:payments.view')
            ->where('id', $id);

        // Manual decision about an old QR payment without a final result.
        Route::post(
            'payments/{id}/review',
            [PaymentController::class, 'review']
        )
            ->middleware('permission:payments.approve,payments.reject')
            ->where('id', $id);

        // Settings.
        Route::get(
            'settings',
            [SettingsController::class, 'show']
        )->middleware('permission:settings.view');

        Route::put(
            'settings',
            [SettingsController::class, 'update']
        )->middleware('permission:settings.update');

        // Preferences.
        Route::get(
            'preferences',
            [SettingsController::class, 'preferences']
        );

        Route::put(
            'preferences/{key}',
            [SettingsController::class, 'setPreference']
        )->where('key', '[A-Za-z0-9_.\-]+');

        Route::delete(
            'preferences/{key}',
            [SettingsController::class, 'resetPreference']
        )->where('key', '[A-Za-z0-9_.\-]+');

        // Notifications.
        Route::get(
            'notifications',
            [MiscController::class, 'notifications']
        );

        Route::post(
            'notifications/read',
            [MiscController::class, 'markRead']
        );

        // Search.
        Route::get(
            'search',
            [MiscController::class, 'search']
        );
    });
});
