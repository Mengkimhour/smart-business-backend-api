<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Connects a Google account to a user who is already signed in.
 *
 * 1. The user confirms the password and gets a ticket.
 * 2. The browser takes the ticket to Google sign-in. Google confirms the account.
 * 3. The signed-in page confirms the connection with a code.
 *
 * The ticket and the code belong to one user, work once and end after a short time. So a link
 * that was made by somebody else can never connect a wrong Google account.
 */
class GoogleLinkService
{
    private const TICKET_SECONDS = 120;

    private const OFFER_SECONDS = 300;

    public function issueTicket(User $user): string
    {
        $ticket = Str::random(64);
        Cache::put($this->key('ticket', $ticket), $user->id, self::TICKET_SECONDS);

        return $ticket;
    }

    public function redeemTicket(string $ticket): ?int
    {
        return Cache::pull($this->key('ticket', $ticket));
    }

    /** Google has confirmed the account. It is not connected before the user confirms the code. */
    public function offer(int $userId, string $googleId): string
    {
        $code = Str::random(64);
        Cache::put($this->key('offer', $code), ['user_id' => $userId, 'google_id' => $googleId], self::OFFER_SECONDS);

        return $code;
    }

    /** Connects the account. Returns the reason when it is not possible, or null. */
    public function confirm(User $user, string $code): ?string
    {
        $offer = Cache::pull($this->key('offer', $code));

        if (! is_array($offer) || $offer['user_id'] !== $user->id) {
            return 'google_expired';
        }

        return DB::transaction(function () use ($user, $offer) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->google_id === $offer['google_id']) {
                return null;
            }

            if ($user->google_id !== null || $this->isUsed($offer['google_id'])) {
                return 'google_already_linked';
            }

            $user->forceFill(['google_id' => $offer['google_id']])->save();
            ActivityLogger::record('user.google_connected', $user);

            return null;
        });
    }

    public function disconnect(User $user): void
    {
        $user->forceFill(['google_id' => null])->save();
        ActivityLogger::record('user.google_disconnected', $user);
    }

    public function isUsed(string $googleId): bool
    {
        return User::query()->where('google_id', $googleId)->exists();
    }

    private function key(string $type, string $secret): string
    {
        return "google_link_{$type}:".hash('sha256', $secret);
    }
}
