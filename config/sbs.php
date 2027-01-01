<?php

return [
    'base_currency' => 'USD',
    'currencies' => ['USD', 'KHR'],
    'default_exchange_rate' => 4047.000000,

    // Realistic limits for the USD -> KHR rate. They stop typing mistakes
    // (for example a rate of 1) from changing every price in riel.
    'min_exchange_rate' => 1000,
    'max_exchange_rate' => 10000,

    // "Today", days and months in reports are calculated in this timezone.
    'timezone' => env('BUSINESS_TIMEZONE', 'Asia/Phnom_Penh'),

    // Sign-in tokens: normal session and "remember me".
    'token_hours' => 12,
    'token_remember_days' => 30,

    'min_password_length' => 8,

    // Requests of one user per minute. A cashier with a scanner sends about 3 requests for each product.
    'requests_per_minute' => (int) env('API_REQUESTS_PER_MINUTE', 300),

    // Sign-in, registration and password resets from one address. Guessing one password is stopped earlier (5 tries).
    'sign_in_requests_per_minute' => max(1, (int) env('SIGN_IN_REQUESTS_PER_MINUTE', 20)),

    // Password of the demo accounts (local and testing only).
    'demo_password' => env('DEMO_USER_PASSWORD') ?: 'admin123',

    // All requests from one internet address per minute. A whole shop often shares one address,
    // so this is much higher than the limit of one user.
    'requests_per_minute_per_address' => max(60, (int) env('API_REQUESTS_PER_MINUTE_PER_ADDRESS', 3000)),

    // The highest total of one order or purchase in USD. Also in riel it fits into the database.
    'max_order_total' => '99999999.99',

    // The highest discount (percent) that a role may give alone. Above it a manager must approve
    // the sale. A role can have its own value in Settings > Roles; a super admin has no limit.
    'discount_limits' => [
        'admin' => 100,
        'manager' => 30,
        'sales' => 10,
        'default' => 0,
    ],

    'permission_groups' => [
        'dashboard' => ['view'],
        'products' => ['view', 'create', 'update', 'delete', 'export', 'cost'],
        'categories' => ['view', 'create', 'update', 'delete'],
        'brands' => ['view', 'create', 'update', 'delete'],
        'customers' => ['view', 'create', 'update', 'delete', 'export'],
        'suppliers' => ['view', 'create', 'update', 'delete'],
        'sales' => ['view', 'create', 'wholesale'],
        'orders' => ['view', 'update', 'delete', 'approve', 'cancel'],
        'refunds' => ['view', 'create', 'approve'],
        'purchases' => ['view', 'create', 'update', 'delete', 'approve'],
        'inventory' => ['view', 'adjust', 'transfer'],
        'expenses' => ['view', 'create', 'update', 'delete', 'approve'],
        'users' => ['view', 'create', 'update', 'delete'],
        'roles' => ['view', 'create', 'update', 'delete', 'manage'],
        'branches' => ['view', 'create', 'update', 'delete', 'all'],
        'reports' => ['view', 'export'],
        'settings' => ['view', 'update', 'financial'],
        'payments' => ['view', 'approve', 'reject'],
        'invitations' => ['view', 'create', 'delete'],
    ],
];
