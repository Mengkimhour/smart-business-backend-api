<?php

namespace App\Models;

use App\Casts\StoredImage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Business extends Model
{
    protected $fillable = [
        'name',
        'subtitle',
        'email',
        'phone',
        'address',
        'logo',
        'base_currency',
        'currency',
        'exchange_rate',
        'tax_rate',
        'low_stock_threshold',
        'receipt_footer',
        'notification_settings',
        'cash_rounding_increment',
        'cash_rounding_method',
    ];

    protected $casts = [
        'exchange_rate' => 'decimal:6',
        'tax_rate' => 'decimal:2',
        'notification_settings' => 'array',
        'logo' => StoredImage::class,
    ];

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function exchangeRates(): HasMany
    {
        return $this->hasMany(ExchangeRate::class);
    }
}
