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

    private int|false|null $branchLimit = false;

    /**
     * The only branch where this user may work. null = every branch (permission "branches.all"),
     * 0 = no branch. When the business has one branch, nobody has to be assigned to it.
     */
    public function branchLimit(): ?int
    {
        if ($this->branchLimit === false) {
            $this->branchLimit = match (true) {
                $this->hasPermission('branches.all') => null,
                $this->branch_id !== null => (int) $this->branch_id,
                default => $this->onlyBranch(),
            };
        }

        return $this->branchLimit;
    }

    private function onlyBranch(): int
    {
        $ids = Branch::withoutGlobalScopes()->where('business_id', $this->business_id)->where('status', 'active')->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : 0;
    }

    /** Stops work in a branch that the user may not use. */
    public function assertBranch(int $branchId): void
    {
        $limit = $this->branchLimit();

        abort_if($limit === 0, 403, 'Your account has no branch. Ask an administrator to choose your branch.');
        abort_if($limit !== null && $limit !== $branchId, 403, 'You do not have access to this branch.');
    }

    /** The branch for a list or report: the requested one, or the only branch of this user. null = all. */
    public function branchFilter(?int $requested): ?int
    {
        $limit = $this->branchLimit();

        if ($limit === null) {
            return $requested;
        }

        $this->assertBranch($requested ?? $limit);

        return $limit;
    }

    /** The highest discount (percent) that this user may give without an approval. */
    public function maxDiscount(): string
    {
        $permissions = $this->permissionNames();

        if (in_array('*', $permissions, true)) {
            return '100.00';
        }

        $slug = str_replace('-', '_', (string) $this->role?->slug);

        return number_format((float) ($this->role?->max_discount_percent
            ?? config("sbs.discount_limits.$slug") ?? config('sbs.discount_limits.default')), 2, '.', '');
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
