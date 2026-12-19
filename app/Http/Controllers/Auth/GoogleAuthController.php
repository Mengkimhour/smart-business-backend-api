<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\GoogleOAuthCode;
use App\Models\User;
use App\Services\InvitationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    private const STATE_TTL_SECONDS = 600;
    private const CODE_TTL_SECONDS = 120;
    private const STATE_COOKIE = 'google_oauth_nonce';

    /**
     * Redirect user to Google
     */
    public function redirect(Request $request)
    {
        try {
            $clientId = config('services.google.client_id');
            $clientSecret = config('services.google.client_secret');

            if (empty($clientId) || empty($clientSecret)) {
                $msg = 'Google Client ID or Secret is not configured in backend/.env';
                if (!$request->expectsJson() && $request->acceptsHtml()) {
                    $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
                    return redirect($frontendUrl . '/#/login?error=' . urlencode($msg));
                }
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                ], 422);
            }

            $nonce = Str::random(64);
            $invitationToken = $request->isMethod('post') ? $request->input('invitation_token') : null;
            Cache::add($this->stateCacheKey($nonce), [
                'invitation_token' => is_string($invitationToken) && $invitationToken !== '' ? $invitationToken : null,
            ], self::STATE_TTL_SECONDS);

            $state = Crypt::encryptString($nonce);
            $targetUrl = Socialite::driver('google')->stateless()->with(['state' => $state])->redirect()->getTargetUrl();

            $cookie = Cookie::make(
                self::STATE_COOKIE,
                $nonce,
                (int) (self::STATE_TTL_SECONDS / 60),
                '/api/v1/auth',
                null,
                $request->isSecure(),
                true,
                false,
                'lax'
            );

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'url' => $targetUrl,
                    ],
                ])->withCookie($cookie);
            }

            return redirect($targetUrl)->withCookie($cookie);
        } catch (\Throwable $e) {
            $msg = 'Google OAuth initiation failed: ' . $e->getMessage();
            if (!$request->expectsJson() && $request->acceptsHtml()) {
                $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
                return redirect($frontendUrl . '/#/login?error=' . urlencode($msg));
            }

            return response()->json([
                'success' => false,
                'message' => $msg,
            ], 500);
        }
    }

    public function callback(Request $request, InvitationService $invitations)
    {
        try {
            $statePayload = $this->consumeState($request);
            if ($statePayload === null) {
                return $this->oauthError($request, 'Invalid or expired OAuth state. Please try signing in again.', 422);
            }

            $googleUser = Socialite::driver('google')
                ->stateless()
                ->user();

            $googleId = trim((string) $googleUser->getId());
            $email = trim((string) ($googleUser->getEmail() ?? ''));
            $emailVerified = $googleUser->user['email_verified'] ?? $googleUser->user['verified_email'] ?? false;

            if ($googleId === '' || $email === '' || $emailVerified !== true) {
                return $this->oauthError($request, 'Google account email could not be verified.', 422);
            }

            $normalizedEmail = strtolower($email);

            $user = User::query()->where('google_id', $googleId)->first();
            $needsLink = false;

            if (!$user) {
                $byEmail = User::query()->whereRaw('LOWER(BTRIM(email)) = ?', [$normalizedEmail])->first();

                if ($byEmail) {
                    if ($byEmail->google_id !== null && (string) $byEmail->google_id !== $googleId) {
                        return $this->oauthError($request, 'This Google account is already linked to a different user.', 409);
                    }

                    $user = $byEmail;
                    $needsLink = true;
                }
            }

            if (!$user) {
                $invitationToken = $statePayload['invitation_token'] ?? null;

                if (!is_string($invitationToken) || $invitationToken === '') {
                    return $this->invitationRequired($request);
                }

                try {
                    $invitation = $invitations->validateToken($invitationToken, $normalizedEmail);
                    $user = DB::transaction(function () use ($invitations, $invitation, $googleUser, $normalizedEmail, $googleId) {
                        $createdUser = $invitations->redeemInvitation($invitation, [
                            'name' => $googleUser->getName()
                                ?? $googleUser->getNickname()
                                ?? 'Google User',
                            'email' => $normalizedEmail,
                            'password' => bcrypt(str()->random(32)),
                        ]);
                        $createdUser->forceFill(['google_id' => $googleId])->save();

                        return $createdUser;
                    });
                } catch (ValidationException $e) {
                    return $this->invitationRequired($request);
                }
            }

            if (!$user->isActive()) {
                return $this->oauthError($request, 'Your account is inactive.', 403);
            }

            if ($needsLink) {
                $user->forceFill(['google_id' => $googleId])->save();
            }

            $user->load('role.permissions', 'branch');

            $plainCode = Str::random(64);
            GoogleOAuthCode::create([
                'user_id' => $user->id,
                'code_hash' => hash('sha256', $plainCode),
                'expires_at' => now()->addSeconds(self::CODE_TTL_SECONDS),
            ]);

            if (!$request->expectsJson() && $request->acceptsHtml()) {
                $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
                return redirect($frontendUrl . '/#/auth/google/callback?code=' . urlencode($plainCode))
                    ->withCookie($this->clearedStateCookie($request));
            }

            return response()->json([
                'success' => true,
                'message' => 'Google login successful',
                'data' => [
                    'code' => $plainCode,
                    'user' => $user,
                ],
            ])->withCookie($this->clearedStateCookie($request));
        } catch (\Exception $e) {
            if (!$request->expectsJson() && $request->acceptsHtml()) {
                $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
                return redirect($frontendUrl . '/#/login?error=' . urlencode($e->getMessage()))
                    ->withCookie($this->clearedStateCookie($request));
            }

            return response()->json([
                'success' => false,
                'message' => 'Google authentication failed',
                'error' => $e->getMessage(),
            ], 500)->withCookie($this->clearedStateCookie($request));
        }
    }

    public function exchange(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
        ]);

        $result = DB::transaction(function () use ($data) {
            $record = GoogleOAuthCode::query()
                ->where('code_hash', hash('sha256', $data['code']))
                ->lockForUpdate()
                ->first();

            if ($record === null || $record->redeemed_at !== null || $record->expires_at->lte(now())) {
                return ['status' => 401];
            }

            $record->forceFill(['redeemed_at' => now()])->save();

            $user = $record->user()->with('role.permissions', 'branch')->first();

            if ($user === null) {
                return ['status' => 401];
            }

            if (!$user->isActive()) {
                return ['status' => 403];
            }

            $token = $user->createToken('google-auth')->plainTextToken;

            return ['status' => 200, 'token' => $token, 'user' => $user];
        });

        if ($result['status'] === 401) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired code.',
                'error' => 'invalid_or_expired_code',
            ], 401);
        }

        if ($result['status'] === 403) {
            return response()->json([
                'success' => false,
                'message' => 'Your account is inactive.',
                'error' => 'account_inactive',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Google login successful',
            'data' => [
                'token' => $result['token'],
                'user' => $result['user'],
            ],
        ]);
    }

    private function consumeState(Request $request): ?array
    {
        $rawState = (string) $request->input('state', '');

        if ($rawState === '') {
            return null;
        }

        try {
            $nonce = Crypt::decryptString($rawState);
        } catch (\Throwable $e) {
            return null;
        }

        $cookieNonce = (string) $request->cookie(self::STATE_COOKIE, '');

        if ($cookieNonce === '' || !hash_equals($nonce, $cookieNonce)) {
            return null;
        }

        $payload = Cache::pull($this->stateCacheKey($nonce));

        return is_array($payload) ? $payload : null;
    }

    private function stateCacheKey(string $nonce): string
    {
        return 'google_oauth_state:' . $nonce;
    }

    private function oauthError(Request $request, string $message, int $status)
    {
        if (!$request->expectsJson() && $request->acceptsHtml()) {
            $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
            return redirect($frontendUrl . '/#/login?error=' . urlencode($message))
                ->withCookie($this->clearedStateCookie($request));
        }

        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status)->withCookie($this->clearedStateCookie($request));
    }

    private function invitationRequired(Request $request)
    {
        if (!$request->expectsJson() && $request->acceptsHtml()) {
            $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
            return redirect($frontendUrl . '/#/login?error=invitation_required')
                ->withCookie($this->clearedStateCookie($request));
        }

        return response()->json([
            'success' => false,
            'message' => 'Registration requires a valid invitation.',
            'error' => 'invitation_required',
        ], 422)->withCookie($this->clearedStateCookie($request));
    }

    private function clearedStateCookie(Request $request)
    {
        return Cookie::make(
            self::STATE_COOKIE,
            '',
            -1,
            '/api/v1/auth',
            null,
            $request->isSecure(),
            true,
            false,
            'lax'
        );
    }
}
