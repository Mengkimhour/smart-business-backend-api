<?php

namespace App\Services;

use App\Jobs\SendInvitationEmail;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class InvitationService
{
    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function createInvitation(int $businessId, string $email, int $roleId, int $invitedBy, int $expiresInDays = 7, ?int $branchId = null): array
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

        if ($branchId !== null && !$this->branchBelongsTo($branchId, $businessId)) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch does not belong to your business.'],
            ]);
        }

        $normalizedEmail = $this->normalizeEmail($email);
        $plainToken = Str::random(40);

        $invitation = DB::transaction(function () use ($businessId, $normalizedEmail, $roleId, $branchId, $invitedBy, $expiresInDays, $plainToken) {
            // Two clicks at the same moment must not make two invitations and two emails.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["invitation:{$businessId}:{$normalizedEmail}"]);
            $this->assertCanInvite($businessId, $normalizedEmail);

            return UserInvitation::withoutGlobalScopes()->create([
                'business_id' => $businessId,
                'email' => $normalizedEmail,
                'role_id' => $roleId,
                'branch_id' => $branchId,
                'token_hash' => hash('sha256', $plainToken),
                'token_encrypted' => $plainToken,
                'expires_at' => now()->addDays($expiresInDays),
                'invited_by' => $invitedBy,
            ] + ($this->emailIsConfigured() ? $this->newRequest() : []));
        });
        $this->queueEmail($invitation);

        return [
            'invitation' => $invitation,
            'plain_token' => $plainToken,
        ];
    }

    private function assertCanInvite(int $businessId, string $normalizedEmail): void
    {
        if (User::findByEmail($normalizedEmail)) {
            throw ValidationException::withMessages([
                'email' => ['A user with this email already exists.'],
            ]);
        }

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
    }

    /** The "log" and "array" mailers never reach a real mailbox. */
    public function emailIsConfigured(): bool
    {
        return ! in_array(config('mail.default'), [null, 'log', 'array'], true);
    }

    /**
     * Sends the same link again. While an email is on its way nothing new is queued, so more clicks do no harm.
     *
     * @return bool false when an email was on its way already
     */
    public function resendEmail(int $invitationId, int $businessId): bool
    {
        $invitation = DB::transaction(function () use ($invitationId, $businessId) {
            $invitation = UserInvitation::withoutGlobalScopes()
                ->whereKey($invitationId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->firstOrFail();

            $problem = match (true) {
                $invitation->accepted_at !== null => 'This invitation has already been used.',
                $invitation->revoked_at !== null => 'This invitation has been revoked.',
                ! $invitation->isValid() => 'This invitation has expired.',
                ! $this->emailIsConfigured() => 'Email is not set up on this server.',
                $invitation->emailInProgress() => null,
                ! $invitation->canSendEmail() => 'The link of this older invitation is not stored. Revoke it and create a new one.',
                default => null,
            };
            if ($problem) {
                throw ValidationException::withMessages(['invitation_id' => [$problem]]);
            }

            if ($invitation->emailInProgress()) {
                return null;
            }
            abort_if((bool) $invitation->email_sent_at?->gt(now()->subMinute()), 429, 'This email was sent less than a minute ago.');

            // The new request also stops an older job that still waits.
            $invitation->update($this->newRequest());

            return $invitation;
        });

        if ($invitation) {
            $this->queueEmail($invitation);
        }

        return $invitation !== null;
    }

    private function newRequest(): array
    {
        return [
            'email_status' => 'queued', 'email_request' => (string) Str::uuid(), 'email_attempts' => 0,
            'email_error' => null, 'email_queued_at' => now(), 'email_sent_at' => null,
        ];
    }

    /** Runs after the commit. When the queue does not work, the invitation stays and the link can be copied. */
    private function queueEmail(UserInvitation $invitation): void
    {
        if ($invitation->email_status !== 'queued') {
            return;
        }

        try {
            Bus::dispatch(new SendInvitationEmail($invitation->id, $invitation->email_request));
        } catch (Throwable $e) {
            report($e);
            $invitation->update(['email_status' => 'failed', 'email_error' => 'other']);
        }
    }

    /** Only what emailState() needs, for a page that waits for the result. */
    public function emailStatuses(int $businessId, array $ids): \Illuminate\Database\Eloquent\Collection
    {
        return UserInvitation::withoutGlobalScopes()->where('business_id', $businessId)->whereKey($ids)->orderBy('id')->get([
            'id', 'business_id', 'expires_at', 'accepted_at', 'revoked_at', 'token_encrypted',
            'email_status', 'email_error', 'email_attempts', 'email_queued_at', 'email_sent_at',
        ]);
    }

    /** What the web app shows. "Sent" means that the mail server took the email, not that it is in the inbox. */
    public function emailState(UserInvitation $invitation): array
    {
        return [
            'email_status' => $invitation->email_status,
            'email_error' => $invitation->email_error,
            'email_attempts' => (int) $invitation->email_attempts,
            'email_sent_at' => $invitation->email_sent_at,
            'can_send_email' => $this->emailIsConfigured() && $invitation->canSendEmail(),
        ];
    }

    public function findByToken(string $token): ?UserInvitation
    {
        return UserInvitation::withoutGlobalScopes()->where('token_hash', hash('sha256', $token))->first();
    }

    /** Reason why the invitation cannot be used, or null. Without an email only the state is checked. */
    public function problem(string $token, ?string $email = null): ?string
    {
        $invitation = $this->findByToken($token);

        return match (true) {
            $invitation === null, $invitation->revoked_at !== null => 'invitation_invalid',
            $invitation->accepted_at !== null => 'invitation_used',
            $invitation->expires_at->lte(now()) => 'invitation_expired',
            $email !== null && $this->normalizeEmail($invitation->email) !== $this->normalizeEmail($email) => 'invitation_other_email',
            default => null,
        };
    }

    private function branchBelongsTo(int $branchId, int $businessId): bool
    {
        return Branch::withoutGlobalScopes()->whereKey($branchId)->where('business_id', $businessId)->exists();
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
                'branch_id' => $invitation->branch_id,
                'status' => 'active',
            ]);

            $invitation->update(['accepted_at' => now()]);
            ActivityLogger::record('user.joined_by_invitation', $user, ['invitation_id' => $invitation->id]);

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
            ->with(['role:id,name,slug', 'branch:id,name', 'inviter:id,name,email'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }
}
