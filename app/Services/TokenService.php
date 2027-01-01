<?php

namespace App\Services;

use App\Models\User;

/** Creates and removes sign-in tokens. Every token has an end date. */
class TokenService
{
    public function issue(User $user, string $name = 'spa', bool $remember = false): string
    {
        $expiresAt = $remember
            ? now()->addDays((int) config('sbs.token_remember_days'))
            : now()->addHours((int) config('sbs.token_hours'));

        return $user->createToken($name, ['*'], $expiresAt)->plainTextToken;
    }

    /** Sign out everywhere, or everywhere except the device that is used now. */
    public function revokeAll(User $user, bool $keepCurrent = false): void
    {
        $currentId = $keepCurrent ? $user->currentAccessToken()?->id : null;

        $user->tokens()->when($currentId, fn ($q) => $q->whereKeyNot($currentId))->delete();
    }
}
