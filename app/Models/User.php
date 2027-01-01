<?php

namespace App\Models;

use App\Casts\StoredImage;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $fillable = ['business_id', 'branch_id', 'role_id', 'name', 'email', 'phone', 'avatar', 'password', 'status', 'last_active_at'];

    protected $hidden = ['password', 'remember_token', 'google_id'];

    protected $casts = ['last_active_at' => 'datetime', 'password' => 'hashed', 'avatar' => StoredImage::class];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function preferences(): HasMany
    {
        return $this->hasMany(UserPreference::class);
    }

    /** Flat permission list; '*' for super admin. Backend is the source of truth. */
    public function permissionNames(): array
    {
        if (! $this->relationLoaded('role')) {
            $this->load('role');
        }
        if (! $this->role) {
            // Fallback: check the role directly via role_id if relationship failed
            if ($this->role_id) {
                $role = Role::withoutGlobalScopes()->find($this->role_id);
                if ($role && in_array($role->slug, ['super_admin', 'super-admin'], true)) {
                    return ['*'];
                }
            }

            return [];
        }
        if (in_array($this->role->slug, ['super_admin', 'super-admin'], true)) {
            return ['*'];
        }
        $this->role->loadMissing('permissions');

        return $this->role->permissions->pluck('name')->all();
    }

    public function hasPermission(string|array $permission): bool
    {
        $granted = $this->permissionNames();
        if (in_array('*', $granted, true)) {
            return true;
        }
        foreach ((array) $permission as $p) {
            if (in_array($p, $granted, true)) {
                return true;
            }
        }

        return false;
    }

    /** Email addresses are saved in lower case, so they are always compared the same way. */
    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = $value === null ? null : mb_strtolower(trim($value));
    }

    /** Find a user by email. Capital letters do not matter, also for accounts saved before this rule. */
    public static function findByEmail(string $email): ?self
    {
        $email = mb_strtolower(trim($email));

        return self::query()->whereRaw('LOWER(BTRIM(email)) = ?', [$email])
            ->orderByRaw('CASE WHEN email = ? THEN 0 ELSE 1 END', [$email])->orderBy('id')->first();
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
