<?php

namespace App\Models;

use App\Casts\StoredImage;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Brand extends Model
{
    use BelongsToBusiness;

    protected $table = 'brands';

    protected $fillable = ['business_id', 'name', 'description', 'website', 'logo', 'status'];

    protected $casts = ['logo' => StoredImage::class];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
