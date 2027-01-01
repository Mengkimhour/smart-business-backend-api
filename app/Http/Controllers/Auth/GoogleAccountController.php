<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\GoogleLinkService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** The signed-in user connects or disconnects the own Google account. */
class GoogleAccountController extends Controller
{
    public function __construct(private GoogleLinkService $links) {}

    public function start(Request $request)
    {
        if (empty(config('services.google.client_id')) || empty(config('services.google.client_secret'))) {
            return ApiResponse::error('Google sign-in is not set up on this server.', 422);
        }

        $this->checkPassword($request);

        if ($request->user()->google_id !== null) {
            return ApiResponse::error('Your account is already connected to Google.', 409);
        }

        return ApiResponse::success(['ticket' => $this->links->issueTicket($request->user())]);
    }

    public function confirm(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:128']]);

        return match ($this->links->confirm($request->user(), $data['code'])) {
            null => ApiResponse::success(['google_connected' => true], 'Google account connected'),
            'google_already_linked' => ApiResponse::error('This Google account already belongs to a different user.', 409),
            default => ApiResponse::error('This Google sign-in has expired. Please try again.', 422),
        };
    }

    public function disconnect(Request $request)
    {
        $this->checkPassword($request);
        $this->links->disconnect($request->user());

        return ApiResponse::success(['google_connected' => false], 'Google account disconnected');
    }

    /** An open screen is not enough to change how somebody can sign in. */
    private function checkPassword(Request $request): void
    {
        $data = $request->validate(['current_password' => ['required', 'string']]);

        if (! Hash::check($data['current_password'], $request->user()->password)) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }
    }
}
