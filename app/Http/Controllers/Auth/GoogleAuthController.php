<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\GoogleOAuthCode;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\GoogleLinkService;
use App\Services\InvitationService;
use App\Services\TokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
    public function redirect(Request $request, GoogleLinkService $links)
    {
        if ($answer = $this->toCallbackHost($request)) {
            return $answer;
        }

        // Set when a signed-in user connects the own Google account.
        $ticket = $request->isMethod('post') ? $request->input('link_ticket') : null;
        $request->attributes->set('google_link', is_string($ticket) && $ticket !== '');

        try {
            $clientId = config('services.google.client_id');
            $clientSecret = config('services.google.client_secret');

            if (empty($clientId) || empty($clientSecret)) {
                $msg = 'Google sign-in is not set up on this server. Please use your password.';
                if (!$request->expectsJson() && $request->acceptsHtml()) {
                    $frontendUrl = config('app.frontend_url');
                    return redirect($frontendUrl . $this->errorPage($request, 'google_not_configured'));
                }
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                ], 422);
            }

            $linkUserId = null;
            if ($request->attributes->get('google_link')) {
                $linkUserId = $links->redeemTicket($ticket);
                if ($linkUserId === null) {
                    return $this->oauthError($request, 'google_expired', 'This request has expired. Please try again.', 422);
                }
            }

            $nonce = Str::random(64);
            $invitationToken = $request->isMethod('post') ? $request->input('invitation_token') : null;
            Cache::add($this->stateCacheKey($nonce), [
                'invitation_token' => is_string($invitationToken) && $invitationToken !== '' ? $invitationToken : null,
                'link_user_id' => $linkUserId,
            ], self::STATE_TTL_SECONDS);

            $state = Crypt::encryptString($nonce);
            $targetUrl = Socialite::driver('google')->stateless()->with([
                'state' => $state,
                // Without this Google silently takes the last account, also after it was refused here.
                'prompt' => 'select_account',
            ])->redirect()->getTargetUrl();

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
            // Technical details go to the log, not to the user.
            Log::error('Google sign-in could not start.', ['exception' => $e::class, 'message' => $e->getMessage()]);
            $msg = 'Google sign-in is not available now. Please try again later or use your password.';
            if (!$request->expectsJson() && $request->acceptsHtml()) {
                $frontendUrl = config('app.frontend_url');
                return redirect($frontendUrl . $this->errorPage($request, 'google_unavailable'));
            }

            return response()->json([
                'success' => false,
                'message' => $msg,
            ], 500);
        }
    }

    public function callback(Request $request, InvitationService $invitations, GoogleLinkService $links)
    {
        try {
            $statePayload = $this->consumeState($request);
            if ($statePayload === null) {
                return $this->oauthError($request, 'google_expired', 'Invalid or expired OAuth state. Please try signing in again.', 422);
            }

            $linkUserId = $statePayload['link_user_id'] ?? null;
            $request->attributes->set('google_link', $linkUserId !== null);

            if ($request->query('error') === 'access_denied') {
                return $this->oauthError($request, 'google_cancelled', 'Google sign-in was cancelled.', 422);
            }

            $googleUser = Socialite::driver('google')
                ->stateless()
                ->user();

            $googleId = trim((string) $googleUser->getId());
            $email = trim((string) ($googleUser->getEmail() ?? ''));
            $emailVerified = $googleUser->user['email_verified'] ?? $googleUser->user['verified_email'] ?? false;

            if ($googleId === '' || $email === '' || $emailVerified !== true) {
                return $this->oauthError($request, 'google_email_not_verified', 'Google account email could not be verified.', 422);
            }

            if ($linkUserId !== null) {
                if ($links->isUsed($googleId)) {
                    return $this->oauthError($request, 'google_already_linked', 'This Google account is already linked to a different user.', 409);
                }

                return redirect(config('app.frontend_url') . '/#/profile?google_code=' . urlencode($links->offer($linkUserId, $googleId)))
                    ->withCookie($this->clearedStateCookie($request));
            }

            $normalizedEmail = strtolower($email);

            $user = User::query()->where('google_id', $googleId)->first();
            $needsLink = false;

            if (!$user) {
                $byEmail = User::query()->whereRaw('LOWER(BTRIM(email)) = ?', [$normalizedEmail])->first();

                if ($byEmail) {
                    if ($byEmail->google_id !== null && (string) $byEmail->google_id !== $googleId) {
                        return $this->oauthError($request, 'google_already_linked', 'This Google account is already linked to a different user.', 409);
                    }

                    if (!$this->googleOwnsAddress($normalizedEmail, $googleUser->user)) {
                        return $this->oauthError($request, 'google_link_required', 'Sign in with your password and connect Google in your profile.', 409);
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

                if ($problem = $invitations->problem($invitationToken, $normalizedEmail)) {
                    return $this->invitationRequired($request, $problem);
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
                    return $this->invitationRequired($request, 'invitation_invalid');
                }
            }

            if (!$user->isActive()) {
                return $this->oauthError($request, 'account_inactive', 'Your account is inactive.', 403);
            }

            if ($needsLink) {
                $user->forceFill(['google_id' => $googleId])->save();
                ActivityLogger::record('user.google_connected', $user, ['by' => 'email']);
            }

            $user->load('role.permissions', 'branch');

            $plainCode = Str::random(64);
            GoogleOAuthCode::create([
                'user_id' => $user->id,
                'code_hash' => hash('sha256', $plainCode),
                'expires_at' => now()->addSeconds(self::CODE_TTL_SECONDS),
            ]);

            if (!$request->expectsJson() && $request->acceptsHtml()) {
                $frontendUrl = config('app.frontend_url');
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
        } catch (\Throwable $e) {
            Log::error('Google sign-in failed.', ['exception' => $e::class, 'message' => $e->getMessage()]);
            $msg = 'Google sign-in failed. Please try again.';

            if (!$request->expectsJson() && $request->acceptsHtml()) {
                $frontendUrl = config('app.frontend_url');
                return redirect($frontendUrl . $this->errorPage($request, 'google_failed'))
                    ->withCookie($this->clearedStateCookie($request));
            }

            return response()->json([
                'success' => false,
                'message' => $msg,
                'error' => 'google_sign_in_failed',
            ], 500)->withCookie($this->clearedStateCookie($request));
        }
    }

    public function exchange(Request $request, TokenService $tokens)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
        ]);

        $result = DB::transaction(function () use ($data, $tokens) {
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

            $token = $tokens->issue($user, 'google-auth');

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

    /**
     * The browser sends the state cookie back only to the host that set it. When the page was opened
     * with another name of this server (127.0.0.1 instead of localhost), start again on the host
     * that Google returns to. This happens once, so a wrong setting cannot make a loop.
     */
    private function toCallbackHost(Request $request)
    {
        $callback = parse_url((string) config('services.google.redirect'));

        if ($request->expectsJson() || $request->query('host') === 'callback'
            || empty($callback['scheme']) || empty($callback['host']) || $callback['host'] === $request->getHost()) {
            return null;
        }

        $port = isset($callback['port']) ? ':' . $callback['port'] : '';

        // 307 keeps the form with the invitation or the ticket.
        return redirect("{$callback['scheme']}://{$callback['host']}{$port}/api/v1/auth/google/redirect?host=callback", 307);
    }

    /**
     * Google confirms an address for sure only when Google also runs the mailbox: Gmail and Google
     * Workspace ("hd"). Any other address could belong to a different person today.
     * See https://developers.google.com/identity/sign-in/web/backend-auth
     */
    private function googleOwnsAddress(string $email, array $claims): bool
    {
        return str_ends_with($email, '@gmail.com') || str_ends_with($email, '@googlemail.com') || !empty($claims['hd']);
    }

    private function errorPage(Request $request, string $code): string
    {
        return ($request->attributes->get('google_link') ? '/#/profile?google_error=' : '/#/login?error=') . $code;
    }

    private function stateCacheKey(string $nonce): string
    {
        return 'google_oauth_state:' . $nonce;
    }

    /** The web app gets only a code. A text in the address could be changed by anyone who sends a link. */
    private function oauthError(Request $request, string $code, string $message, int $status)
    {
        if (!$request->expectsJson() && $request->acceptsHtml()) {
            $frontendUrl = config('app.frontend_url');
            return redirect($frontendUrl . $this->errorPage($request, $code))
                ->withCookie($this->clearedStateCookie($request));
        }

        return response()->json([
            'success' => false,
            'message' => $message,
            'error' => $code,
        ], $status)->withCookie($this->clearedStateCookie($request));
    }

    private function invitationRequired(Request $request, string $reason = 'invitation_required')
    {
        if (!$request->expectsJson() && $request->acceptsHtml()) {
            $frontendUrl = config('app.frontend_url');
            return redirect($frontendUrl . '/#/login?error=' . $reason)
                ->withCookie($this->clearedStateCookie($request));
        }

        return response()->json([
            'success' => false,
            'message' => 'Registration requires a valid invitation.',
            'error' => 'invitation_required',
            'reason' => $reason,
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
