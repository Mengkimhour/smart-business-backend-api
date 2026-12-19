<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoogleOAuthCode extends Model
{
    protected $table = 'google_oauth_codes';

    protected $fillable = [
        'user_id',
        'code_hash',
        'expires_at',
        'redeemed_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'redeemed_at' => 'datetime',
    ];

    protected $hidden = ['code_hash'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopePending($query)
    {
        return $query->whereNull('redeemed_at')
            ->where('expires_at', '>', now());
    }

    public function scopeExpired($query)
    {
        return $query->where('expires_at', '<=', now());
    }

    public function scopeRedeemed($query)
    {
        return $query->whereNotNull('redeemed_at');
    }

    public function isValid(): bool
    {
        return $this->redeemed_at === null
            && $this->expires_at->gt(now());
    }
}
