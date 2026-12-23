<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvitationService
{
    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function createInvitation(int $businessId, string $email, int $roleId, int $invitedBy, int $expiresInDays = 7): array
    {
        $role = Role::withoutGlobalScopes()
            ->whereKey($roleId)
            ->where('business_id', $businessId)
            ->first();

        if (!$role) {
            throw ValidationException::withMessages([
                'role_id' => ['The selected role does not belong to your business.'],
            ]);
        }

        $normalizedSlug = str_replace('-', '_', strtolower(trim((string) $role->slug)));
        if (in_array($normalizedSlug, ['super_admin', 'admin'], true)) {
            throw ValidationException::withMessages([
                'role_id' => ['Invitations cannot be issued for privileged roles.'],
            ]);
        }

        $normalizedEmail = $this->normalizeEmail($email);

        $existingPending = UserInvitation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereRaw('LOWER(BTRIM(email)) = ?', [$normalizedEmail])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->exists();

        if ($existingPending) {
            throw ValidationException::withMessages([
                'email' => ['A pending invitation already exists for this email.'],
            ]);
        }

        $plainToken = Str::random(40);
        $tokenHash = hash('sha256', $plainToken);

        $invitation = UserInvitation::withoutGlobalScopes()->create([
            'business_id' => $businessId,
            'email' => $normalizedEmail,
            'role_id' => $roleId,
            'token_hash' => $tokenHash,
            'expires_at' => now()->addDays($expiresInDays),
            'invited_by' => $invitedBy,
        ]);

        return [
            'invitation' => $invitation,
            'plain_token' => $plainToken,
        ];
    }

    public function validateToken(string $token, string $email): UserInvitation
    {
        $tokenHash = hash('sha256', $token);

        $invitation = UserInvitation::withoutGlobalScopes()
            ->where('token_hash', $tokenHash)
            ->first();

        $normalizedSuppliedEmail = $this->normalizeEmail($email);
        if (!$invitation || $normalizedSuppliedEmail === '' || !hash_equals($this->normalizeEmail($invitation->email), $normalizedSuppliedEmail)) {
            throw ValidationException::withMessages([
                'invitation_token' => ['Invalid invitation token or email mismatch.'],
            ]);
        }

        if (!$invitation->isValid()) {
            if ($invitation->revoked_at !== null) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['This invitation has been revoked.'],
                ]);
            }
            if ($invitation->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['This invitation has already been used.'],
                ]);
            }
            if ($invitation->expires_at->lte(now())) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['This invitation has expired.'],
                ]);
            }
            throw ValidationException::withMessages([
                'invitation_token' => ['This invitation is no longer valid.'],
            ]);
        }

        return $invitation;
    }

    public function redeemInvitation(UserInvitation $invitation, array $userData): User
    {
        return DB::transaction(function () use ($invitation, $userData) {
            $invitation = UserInvitation::withoutGlobalScopes()
                ->whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$invitation->isValid()) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['This invitation is no longer valid.'],
                ]);
            }

            $normalizedSuppliedEmail = $this->normalizeEmail((string) ($userData['email'] ?? ''));
            if ($normalizedSuppliedEmail === '' || !hash_equals($this->normalizeEmail($invitation->email), $normalizedSuppliedEmail)) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['Invalid invitation token or email mismatch.'],
                ]);
            }

            $role = Role::withoutGlobalScopes()
                ->whereKey($invitation->role_id)
                ->where('business_id', $invitation->business_id)
                ->first();

            if (!$role) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['This invitation is no longer valid.'],
                ]);
            }

            $normalizedSlug = str_replace('-', '_', strtolower(trim((string) $role->slug)));
            if (in_array($normalizedSlug, ['super_admin', 'admin'], true)) {
                throw ValidationException::withMessages([
                    'invitation_token' => ['This invitation is no longer valid.'],
                ]);
            }

            if (User::query()->whereRaw('LOWER(BTRIM(email)) = ?', [$normalizedSuppliedEmail])->exists()) {
                throw ValidationException::withMessages([
                    'email' => ['A user with this email already exists.'],
                ]);
            }

            $user = User::create([
                'name' => $userData['name'],
                'email' => $normalizedSuppliedEmail,
                'password' => $userData['password'],
                'business_id' => $invitation->business_id,
                'role_id' => $invitation->role_id,
                'status' => 'active',
            ]);

            $invitation->update(['accepted_at' => now()]);

            return $user;
        });
    }

    public function revokeInvitation(int $invitationId, int $businessId): void
    {
        DB::transaction(function () use ($invitationId, $businessId) {
            $invitation = UserInvitation::withoutGlobalScopes()
                ->whereKey($invitationId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($invitation->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'invitation_id' => ['Cannot revoke an already accepted invitation.'],
                ]);
            }

            if ($invitation->revoked_at !== null) {
                throw ValidationException::withMessages([
                    'invitation_id' => ['This invitation has already been revoked.'],
                ]);
            }

            $invitation->update(['revoked_at' => now()]);
        });
    }

    public function listInvitations(int $businessId): \Illuminate\Database\Eloquent\Collection
    {
        return UserInvitation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->with(['role:id,name,slug', 'inviter:id,name,email'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }
}
