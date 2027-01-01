<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Rules\ImageValue;
use App\Services\ActivityLogger;
use App\Services\Bakong\BakongAccountVerificationService;
use App\Services\CurrencyService;
use App\Services\PreferenceService;
use App\Support\ApiResponse;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SettingsController extends Controller
{
    /**
     * GET /settings/public
     * Name and logo for the sign-in page. When the server is used by more
     * than one business, nobody knows yet which one signs in, so nothing is shown.
     */
    public function publicSettings()
    {
        $data = Cache::remember('settings:public', 300, function () {
            $businesses = Business::query()->orderBy('id')->limit(2)->get();

            if ($businesses->count() !== 1) {
                return ['business_name' => null, 'business_subtitle' => null, 'business_logo' => null];
            }

            $b = $businesses->first();

            return [
                'business_name' => $b->name,
                'business_subtitle' => $b->subtitle,
                'business_logo' => $b->logo,
                'currency' => $b->currency,
                'exchange_rate' => (float) $b->exchange_rate,
                'tax_rate' => (float) $b->tax_rate,
            ];
        });

        return ApiResponse::success($data);
    }

    /**
     * GET /settings/context
     * What every page needs (name, logo, currency, rate, tax). Every signed-in
     * user may read it, also without the settings permission.
     */
    public function context(Request $request, CurrencyService $currency)
    {
        $b = $request->user()->business;

        return ApiResponse::success([
            'business_name' => $b->name,
            'business_subtitle' => $b->subtitle,
            'business_logo' => $b->logo,
            'business_phone' => $b->phone,
            'business_address' => $b->address,
            'base_currency' => CurrencyService::BASE,
            'currency' => $b->currency,
            'exchange_rate' => (float) $currency->currentRate($b),
            'tax_rate' => (float) $b->tax_rate,
            'low_stock_threshold' => $b->low_stock_threshold,
            'receipt_footer' => $b->receipt_footer,
            'timezone' => BusinessTime::zone(),
        ]);
    }

    /**
     * GET /settings
     * Return settings for the authenticated user's business.
     */
    public function show(Request $request)
    {
        return ApiResponse::success($this->serialize($request->user()->business));
    }

    /**
     * PUT /settings
     * Update settings for the authenticated user's business.
     */
    public function update(Request $request, CurrencyService $currency)
    {
        $data = $request->validate([
            'business_name' => [
                'sometimes',
                'string',
                'max:120',
            ],
            'business_subtitle' => [
                'nullable',
                'string',
                'max:120',
            ],
            'business_logo' => [
                'nullable',
                new ImageValue(),
            ],
            'business_email' => [
                'nullable',
                'email',
            ],
            'business_phone' => [
                'nullable',
                'string',
                'max:40',
            ],
            'business_address' => [
                'nullable',
                'string',
                'max:500',
            ],

            'currency' => [
                'sometimes',
                'in:USD,KHR',
            ],
            'exchange_rate' => [
                'sometimes',
                'numeric',
                'min:'.config('sbs.min_exchange_rate'),
                'max:'.config('sbs.max_exchange_rate'),
            ],
            'tax_rate' => [
                'sometimes',
                'numeric',
                'min:0',
                'max:100',
            ],
            'low_stock_threshold' => [
                'sometimes',
                'integer',
                'min:0',
            ],
            'receipt_footer' => [
                'nullable',
                'string',
                'max:200',
            ],

            // Bakong Individual merchant configuration.
            'bakong_account_id' => [
                'sometimes',
                'nullable',
                'string',
                'max:32',
            ],
            'bakong_merchant_name' => [
                'sometimes',
                'nullable',
                'string',
                'max:25',
            ],
            'bakong_merchant_city' => [
                'sometimes',
                'nullable',
                'string',
                'max:15',
            ],

            'notify_low_stock' => [
                'sometimes',
                'boolean',
            ],
            'notify_orders' => [
                'sometimes',
                'boolean',
            ],
            'notify_reports' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $bakongFields = [
            'bakong_account_id',
            'bakong_merchant_name',
            'bakong_merchant_city',
        ];

        $hasBakongFields = array_intersect(
            $bakongFields,
            array_keys($data)
        ) !== [];

        if (
            $hasBakongFields
            && !$request->user()->hasPermission('bakong.update')
        ) {
            return ApiResponse::error(
                'You do not have permission to perform this action.',
                403
            );
        }

        $b = $request->user()->business;

        // Currency, rate and tax change the price of every sale. Sending the
        // same value again is allowed, because the form sends all fields.
        $current = [
            'currency' => $b->currency,
            'exchange_rate' => (float) $currency->currentRate($b),
            'tax_rate' => (float) $b->tax_rate,
        ];
        $financial = array_filter(
            array_intersect_key($data, $current),
            fn ($value, $key) => $key === 'currency' ? $value !== $current[$key] : (float) $value !== $current[$key],
            ARRAY_FILTER_USE_BOTH
        );

        if ($financial !== [] && ! $request->user()->hasPermission('settings.financial')) {
            return ApiResponse::error('You do not have permission to change the currency, exchange rate or tax rate.', 403);
        }

        $map = [
            'business_name' => 'name',
            'business_subtitle' => 'subtitle',
            'business_logo' => 'logo',
            'business_email' => 'email',
            'business_phone' => 'phone',
            'business_address' => 'address',
        ];

        $attrs = [];

        foreach ($data as $key => $value) {
            if (isset($map[$key])) {
                $attrs[$map[$key]] = $value;
            } elseif (
                in_array($key, [
                    'currency',
                    'tax_rate',
                    'low_stock_threshold',
                    'receipt_footer',
                    'bakong_account_id',
                    'bakong_merchant_name',
                    'bakong_merchant_city',
                ], true)
            ) {
                $attrs[$key] = $value;
            }
        }

        $notify = array_intersect_key(
            $data,
            array_flip([
                'notify_low_stock',
                'notify_orders',
                'notify_reports',
            ])
        );

        if ($notify) {
            $attrs['notification_settings'] = array_merge(
                $b->notification_settings ?? [],
                $notify
            );
        }

        if (array_key_exists('bakong_account_id', $data)) {
            DB::transaction(function () use ($b, $attrs, $data) {
                $current = Business::query()
                    ->whereKey($b->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($data['bakong_account_id'] !== $current->bakong_account_id) {
                    $attrs['bakong_verification_status'] = 'unverified';
                    $attrs['bakong_verified_at'] = null;
                }

                $current->update($attrs);
            });
            $b->refresh();
        } else {
            $b->update($attrs);
        }

        if (isset($financial['exchange_rate'])) {
            $currency->setRate(
                $b,
                (float) $data['exchange_rate'],
                $request->user()->id
            );
        }

        if ($financial !== []) {
            ActivityLogger::record('settings.financial_changed', null, [
                'before' => array_intersect_key($current, $financial), 'after' => $financial,
            ], $b->id);
        }

        Cache::forget('settings:public');

        return ApiResponse::success(
            $this->serialize($b->fresh()),
            'Settings saved'
        );
    }

    /**
     * POST /settings/bakong/verify
     * Verify the authenticated business's Bakong merchant account.
     */
    public function verifyBakongAccount(
        Request $request,
        BakongAccountVerificationService $verification
    ) {
        $business = $request->user()->business;

        try {
            $result = $verification->verify($business);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error(
                $e->getMessage(),
                422
            );
        }

        return ApiResponse::success(
            $result,
            'Bakong account verification completed'
        );
    }

    public function preferences(
        Request $request,
        PreferenceService $prefs
    ) {
        return ApiResponse::success(
            $prefs->all($request->user())
        );
    }

    public function setPreference(
        Request $request,
        PreferenceService $prefs,
        string $key
    ) {
        $prefs->set(
            $request->user(),
            $key,
            $request->input('value')
        );

        return ApiResponse::success(null, 'Preference saved');
    }

    public function resetPreference(
        Request $request,
        PreferenceService $prefs,
        string $key
    ) {
        $prefs->reset(
            $request->user(),
            $key
        );

        return ApiResponse::success(null, 'Preference reset');
    }

    private function serialize(Business $b): array
    {
        $n = $b->notification_settings ?? [];

        return [
            'business_name' => $b->name,
            'business_subtitle' => $b->subtitle,
            'business_logo' => $b->logo,
            'business_email' => $b->email,
            'business_phone' => $b->phone,
            'business_address' => $b->address,

            'base_currency' => $b->base_currency ?: CurrencyService::BASE,
            'currency' => $b->currency,
            'exchange_rate' => (float) app(CurrencyService::class)->currentRate($b),
            'tax_rate' => (float) $b->tax_rate,
            'low_stock_threshold' => $b->low_stock_threshold,
            'receipt_footer' => $b->receipt_footer,

            // Business-specific Bakong merchant configuration.
            'bakong_account_id' => $b->bakong_account_id,
            'bakong_merchant_name' => $b->bakong_merchant_name,
            'bakong_merchant_city' => $b->bakong_merchant_city,

            // Bakong account verification.
            'bakong_verification_status' => $b->bakong_verification_status,
            'bakong_verified_at' => $b->bakong_verified_at?->toISOString(),

            'notify_low_stock' => $n['notify_low_stock'] ?? true,
            'notify_orders' => $n['notify_orders'] ?? true,
            'notify_reports' => $n['notify_reports'] ?? false,
        ];
    }
}
