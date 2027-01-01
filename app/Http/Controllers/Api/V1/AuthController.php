<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use App\Rules\ImageValue;
use App\Services\AccessControlService;
use App\Services\ActivityLogger;
use App\Services\InvitationService;
use App\Services\PasswordResetService;
use App\Services\TokenService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** User authentication: login, register, logout, profile, password reset, invitations. */
class AuthController extends Controller
{
    public function __construct(private TokenService $tokens) {}

    public function login(LoginRequest $request)
    {
        $key = 'login:'.strtolower($request->email).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return ApiResponse::error('Too many login attempts. Please try again later.', 429);
        }

        $user = User::findByEmail($request->email)?->load('role.permissions', 'branch');
        if (! $user || ! Hash::check($request->password, $user->password)) {
            RateLimiter::hit($key, 60);

            return ApiResponse::error('Invalid email or password.', 401);
        }
        if (! $user->isActive()) {
            return ApiResponse::error('Your account is inactive.', 403);
        }
        RateLimiter::clear($key);

        $user->forceFill(['last_active_at' => now()])->save();
        $token = $this->tokens->issue($user, remember: $request->boolean('remember'));

        return ApiResponse::success(['token' => $token, 'user' => $this->profile($user)]);
    }

    public function me(Request $request)
    {
        return ApiResponse::success($this->profile($request->user()->load('role.permissions', 'branch')));
    }

    public function logout(Request $request)
    {
        // Only this device is signed out. Other devices keep their session.
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::success(null, 'Logged out');
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:100'], 'phone' => ['nullable', 'string', 'max:40'], 'avatar' => ['nullable', new ImageValue]]);
        $request->user()->update($data);

        return ApiResponse::success($this->profile($request->user()->fresh('role.permissions', 'branch')), 'Profile updated');
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate(['current_password' => ['required', 'string'], 'new_password' => ['required', 'string', 'min:'.config('sbs.min_password_length'), 'max:72', 'different:current_password']]);
        if (! Hash::check($data['current_password'], $request->user()->password)) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }
        $request->user()->update(['password' => $data['new_password']]);
        $this->tokens->revokeAll($request->user(), keepCurrent: true);
        ActivityLogger::record('user.password_changed', $request->user());

        return ApiResponse::success(null, 'Password changed. Other devices were signed out.');
    }

    public function createInvitation(Request $request, InvitationService $invitations, AccessControlService $access)
    {
        $user = $request->user();

        if (! $user->hasPermission(['invitations.create', 'users.create'])) {
            return ApiResponse::error('You do not have permission to create invitations.', 403);
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'branch_id' => ['nullable', 'integer'],
            'expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);

        $access->assertCanAssignRole($user, (int) $data['role_id']);
        $data['branch_id'] = $access->branchFor($user, (int) $data['role_id'], isset($data['branch_id']) ? (int) $data['branch_id'] : null);

        $result = $invitations->createInvitation(
            $user->business_id,
            $data['email'],
            $data['role_id'],
            $user->id,
            $data['expires_in_days'] ?? 7,
            isset($data['branch_id']) ? (int) $data['branch_id'] : null,
        );
        ActivityLogger::record('user.invited', $result['invitation'], ['role_id' => (int) $data['role_id']]);

        return ApiResponse::success([
            'invitation' => [
                'id' => $result['invitation']->id,
                'email' => $result['invitation']->email,
                'role' => $result['invitation']->role?->only(['id', 'name', 'slug']),
                'branch' => $result['invitation']->branch?->only(['id', 'name']),
                'expires_at' => $result['invitation']->expires_at,
                'created_at' => $result['invitation']->created_at,
            ] + $invitations->emailState($result['invitation']),
            'token' => $result['plain_token'],
            'email_status' => $result['invitation']->email_status ?? 'not_configured',
        ], 'Invitation created', 201);
    }

    public function listInvitations(Request $request, InvitationService $invitations)
    {
        $user = $request->user();

        if (! $user->hasPermission(['invitations.view', 'users.view'])) {
            return ApiResponse::error('You do not have permission to view invitations.', 403);
        }

        $invitationsList = $invitations->listInvitations($user->business_id);

        return ApiResponse::success([
            'invitations' => $invitationsList->map(function ($inv) use ($invitations) {
                return [
                    'id' => $inv->id,
                    'email' => $inv->email,
                    'role' => $inv->role?->only(['id', 'name', 'slug']),
                    'branch' => $inv->branch?->only(['id', 'name']),
                    'status' => $inv->accepted_at ? 'accepted' : ($inv->revoked_at ? 'revoked' : ($inv->expires_at->lte(now()) ? 'expired' : 'pending')),
                    'expires_at' => $inv->expires_at,
                    'accepted_at' => $inv->accepted_at,
                    'revoked_at' => $inv->revoked_at,
                    'invited_by' => $inv->inviter?->only(['id', 'name', 'email']),
                    'created_at' => $inv->created_at,
                ] + $invitations->emailState($inv);
            }),
        ]);
    }

    /** A small answer for the page that waits until the emails are sent. */
    public function invitationEmailStatus(Request $request, InvitationService $invitations)
    {
        $user = $request->user();

        if (! $user->hasPermission(['invitations.view', 'users.view'])) {
            return ApiResponse::error('You do not have permission to view invitations.', 403);
        }

        $ids = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']])['ids'];

        return ApiResponse::success([
            'invitations' => $invitations->emailStatuses($user->business_id, $ids)->map(fn ($inv) => ['id' => $inv->id] + $invitations->emailState($inv)),
        ]);
    }

    public function resendInvitation(Request $request, InvitationService $invitations, int $id)
    {
        $user = $request->user();

        if (! $user->hasPermission(['invitations.create', 'users.create'])) {
            return ApiResponse::error('You do not have permission to send invitations.', 403);
        }

        $queued = $invitations->resendEmail($id, $user->business_id);
        $invitation = $invitations->emailStatuses($user->business_id, [$id])->first();
        if ($queued) {
            ActivityLogger::record('user.invitation_resent', $invitation);
        }

        return ApiResponse::success(['invitation' => ['id' => $id] + $invitations->emailState($invitation)], $queued ? 'The email is queued.' : 'The email is already on its way.', 202);
    }

    public function revokeInvitation(Request $request, InvitationService $invitations, int $id)
    {
        $user = $request->user();

        if (! $user->hasPermission(['invitations.delete', 'users.delete'])) {
            return ApiResponse::error('You do not have permission to revoke invitations.', 403);
        }

        $invitations->revokeInvitation($id, $user->business_id);

        return ApiResponse::success(null, 'Invitation revoked');
    }

    /** What the invited person sees before joining. Only the owner of the link knows the token. */
    public function previewInvitation(Request $request, InvitationService $invitations)
    {
        $token = $request->validate(['token' => ['required', 'string', 'max:255']])['token'];

        if ($problem = $invitations->problem($token)) {
            return response()->json(['success' => false, 'message' => 'This invitation cannot be used.', 'error' => $problem], 422);
        }

        $invitation = $invitations->findByToken($token);

        return ApiResponse::success([
            'email' => $invitation->email,
            'business_name' => Business::query()->whereKey($invitation->business_id)->value('name'),
            'role_name' => Role::withoutGlobalScopes()->whereKey($invitation->role_id)->value('name'),
            'expires_at' => $invitation->expires_at,
        ]);
    }

    public function register(LoginRequest $request, InvitationService $invitations)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:'.config('sbs.min_password_length'), 'max:72', 'confirmed'],
            'invitation_token' => ['required', 'string'],
        ]);

        $invitation = $invitations->validateToken($data['invitation_token'], $data['email']);

        $user = $invitations->redeemInvitation($invitation, [
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);

        $token = $this->tokens->issue($user);

        return ApiResponse::success(['token' => $token, 'user' => $this->profile($user->load('role.permissions', 'branch'))], 'Registered', 201);
    }

    /** The answer and its speed are the same for every address. A job looks up the account later. */
    public function forgotPassword(Request $request, PasswordResetService $resets)
    {
        $resets->request($request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email']);

        return ApiResponse::success(null, 'If an account exists with this email address, a password reset link will be sent.');
    }

    public function resetPassword(Request $request)
    {
        $request->validate(['token' => ['required'], 'email' => ['required', 'email'], 'password' => ['required', 'string', 'confirmed', 'min:'.config('sbs.min_password_length'), 'max:72']]);

        $status = Password::reset(
            ['email' => User::findByEmail($request->email)?->email ?? $request->email] + $request->only('password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => $password,
                ])->save();

                // Revoke all existing Sanctum tokens after password reset.
                $this->tokens->revokeAll($user);
            }
        );

        return $status === Password::PASSWORD_RESET ? ApiResponse::success(null, 'Password has been reset.') : ApiResponse::error('This reset link is invalid or has expired.', 422);
    }

    private function profile(User $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'avatar' => $user->avatar, 'status' => $user->status,
            'business_id' => $user->business_id, 'branch_id' => $user->branch_id, 'branch_name' => $user->branch?->name,
            'role' => $user->role ? ['id' => $user->role->id, 'name' => $user->role->name, 'slug' => $user->role->slug] : null,
            'permissions' => $user->permissionNames(),
            // null = every branch, otherwise the only branch where this user works.
            'branch_limit' => $user->branchLimit(),
            'max_discount_percent' => (float) $user->maxDiscount(),
            'google_connected' => $user->google_id !== null,
        ];
    }
}
