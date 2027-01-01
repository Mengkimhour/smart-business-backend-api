<?php

use App\Http\Controllers\Api\V1\{
    AuthController,
    DashboardController,
    InventoryController,
    InventoryTransferController,
    PaymentController,
    MiscController,
    PosController,
    PurchaseController,
    RefundController,
    ResourceController,
    SettingsController
};
use App\Http\Controllers\Auth\GoogleAccountController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // Password reset landing route.
    Route::get(
        'password/reset/{token}',
        // Links from older emails: send the user to the reset page of the web app.
        fn (\Illuminate\Http\Request $request, string $token) => redirect()->away(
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
        'throttle:'.config('sbs.requests_per_minute').',1',
        'writes:90',
        'fresh.reports',
    ])->group(function () {

        // User authentication and profile.
        Route::prefix('auth')->group(function () {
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

            Route::delete(
                'invitations/{id}',
                [AuthController::class, 'revokeInvitation']
            )->whereNumber('id');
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
                ->whereNumber('id');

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
                ->whereNumber('id');

            Route::delete(
                "$resource/{id}",
                [ResourceController::class, 'destroy']
            )
                ->middleware("permission:$resource.delete")
                ->defaults('resource', $resource)
                ->whereNumber('id');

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
                \App\Models\Permission::select(
                    'id',
                    'name',
                    'group',
                    'ability'
                )->orderBy('id')->get()
            )
        )->middleware('permission:roles.view');

        // POS checkout.
        Route::get(
            'pos/config',
            [PosController::class, 'config']
        )->middleware('permission:sales.create');

        Route::post(
            'pos/checkout',
            [PosController::class, 'checkout']
        )->middleware('permission:sales.create');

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
            ->whereNumber('id');

        Route::patch(
            'orders/{id}',
            [PosController::class, 'update']
        )
            ->middleware('permission:orders.update')
            ->whereNumber('id');

        Route::delete(
            'orders/{id}',
            [PosController::class, 'destroy']
        )
            ->middleware('permission:orders.delete')
            ->whereNumber('id');

        Route::post(
            'orders/{id}/mark-paid',
            [PosController::class, 'markPaid']
        )
            ->middleware('permission:orders.approve')
            ->whereNumber('id');

        // Refunds.
        Route::get(
            'orders/{id}/refund-options',
            [RefundController::class, 'options']
        )
            ->middleware('permission:refunds.create')
            ->whereNumber('id');

        Route::post(
            'orders/{id}/refunds',
            [RefundController::class, 'store']
        )
            ->middleware('permission:refunds.create')
            ->whereNumber('id');

        Route::get(
            'refunds',
            [RefundController::class, 'index']
        )->middleware('permission:refunds.view');

        Route::get(
            'refunds/{id}',
            [RefundController::class, 'show']
        )
            ->middleware('permission:refunds.view')
            ->whereNumber('id');

        Route::post(
            'refunds/{id}/confirm',
            [RefundController::class, 'confirm']
        )
            ->middleware('permission:refunds.approve')
            ->whereNumber('id');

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
            ->whereNumber('id');

        Route::post(
            'purchases',
            [PurchaseController::class, 'store']
        )->middleware('permission:purchases.create');

        Route::put(
            'purchases/{id}',
            [PurchaseController::class, 'update']
        )
            ->middleware('permission:purchases.update')
            ->whereNumber('id');

        Route::post(
            'purchases/{id}/cancel',
            [PurchaseController::class, 'cancel']
        )
            ->middleware('permission:purchases.update')
            ->whereNumber('id');

        Route::post(
            'purchases/{id}/payments',
            [PurchaseController::class, 'pay']
        )
            ->middleware('permission:purchases.approve,payments.approve')
            ->whereNumber('id');

        Route::post(
            'purchases/bulk-delete',
            [PurchaseController::class, 'bulkDestroy']
        )->middleware('permission:purchases.delete');

        Route::post(
            'purchases/{id}/receive',
            [PurchaseController::class, 'receive']
        )
            ->middleware('permission:purchases.update')
            ->whereNumber('id');

        Route::delete(
            'purchases/{id}',
            [PurchaseController::class, 'destroy']
        )
            ->middleware('permission:purchases.delete')
            ->whereNumber('id');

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
            ->whereNumber('id');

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
            ->whereNumber('id');

        // The POS asks for the status of the QR payment it has just created.
        Route::post(
            'payments/{id}/check',
            [PaymentController::class, 'check']
        )
            ->middleware('permission:sales.create,payments.approve')
            ->whereNumber('id');

        // Manual decision when the bank gives no clear answer.
        Route::post(
            'payments/{id}/review',
            [PaymentController::class, 'review']
        )
            ->middleware('permission:payments.approve,payments.reject')
            ->whereNumber('id');

        // Development/testing only: mock confirmation endpoint.
        if (app()->environment(['local', 'testing'])) {
            Route::post(
                'payments/{id}/mock-confirm',
                [PaymentController::class, 'mockConfirm']
            )
                ->middleware('permission:payments.approve')
                ->whereNumber('id');
        }

        // Settings.
        Route::get(
            'settings',
            [SettingsController::class, 'show']
        )->middleware('permission:settings.view');

        Route::put(
            'settings',
            [SettingsController::class, 'update']
        )->middleware('permission:settings.update');

        // Bakong merchant account verification.
        Route::post(
            'settings/bakong/verify',
            [SettingsController::class, 'verifyBakongAccount']
        )->middleware('permission:bakong.update');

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
