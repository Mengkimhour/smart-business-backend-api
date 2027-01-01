<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserPreference;

/** User settings, dashboard/navigation preferences — namespaced keys (sbs.dashboard, sbs.layout, theme, language, currency). */
class PreferenceService
{
    public const ALLOWED_PREFIX = ['sbs.', 'theme', 'language', 'currency'];

    /** Nested by the dots in the key: "sbs.dashboard" is returned as {"sbs": {"dashboard": ...}}. */
    public function all(User $user): array
    {
        $nested = [];

        foreach ($user->preferences()->orderBy('key')->pluck('value', 'key') as $key => $value) {
            data_set($nested, $key, $value);
        }

        return $nested;
    }

    public function set(User $user, string $key, mixed $value): void
    {
        abort_unless(collect(self::ALLOWED_PREFIX)->contains(fn ($p) => str_starts_with($key, $p)), 422, 'Unsupported preference key.');
        UserPreference::updateOrCreate(['user_id' => $user->id, 'key' => $key], ['value' => $value]);
    }

    public function reset(User $user, string $key): void
    {
        UserPreference::where('user_id', $user->id)->where('key', $key)->delete();
    }
}
