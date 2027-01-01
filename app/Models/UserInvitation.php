<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserInvitation extends Model
{
    use BelongsToBusiness;

    protected $table = 'user_invitations';

    protected $fillable = [
        'business_id',
        'email',
        'role_id',
        'branch_id',
        'token_hash',
        'expires_at',
        'accepted_at',
        'revoked_at',
        'invited_by',
        'email_status',
        'email_request',
        'email_attempts',
        'email_error',
        'email_queued_at',
        'email_sent_at',
        'token_encrypted',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'accepted_at' => 'datetime',
        'revoked_at' => 'datetime',
        'email_queued_at' => 'datetime',
        'email_sent_at' => 'datetime',
        'token_encrypted' => 'encrypted',
    ];

    protected $hidden = ['token_hash', 'token_encrypted', 'email_request'];

    protected static function booted(): void
    {
        // A used or revoked invitation never needs its link again.
        static::saving(function (self $invitation) {
            if ($invitation->accepted_at || $invitation->revoked_at) {
                $invitation->token_encrypted = null;
            }
        });
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function scopePending($query)
    {
        return $query->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now());
    }

    public function scopeExpired($query)
    {
        return $query->where('expires_at', '<=', now());
    }

    public function scopeRevoked($query)
    {
        return $query->whereNotNull('revoked_at');
    }

    public function isValid(): bool
    {
        return $this->accepted_at === null
            && $this->revoked_at === null
            && $this->expires_at->gt(now());
    }

    /** A job waits or runs. After ten minutes something is wrong, for example no worker runs. */
    public function emailInProgress(): bool
    {
        return in_array($this->email_status, ['queued', 'sending'], true) && $this->email_queued_at?->gt(now()->subMinutes(10));
    }

    /** Invitations from before the email queue have no stored link, so only a new invitation helps. */
    public function canSendEmail(): bool
    {
        return $this->isValid() && $this->getRawOriginal('token_encrypted') !== null && ! $this->emailInProgress();
    }
}
