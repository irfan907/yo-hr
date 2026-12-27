<?php

namespace App\Modules\Staff;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Web pages that staff open from an email. They never sign anyone in to the admin panel.
 */
class StaffPagesController extends Controller
{
    public function __construct(private StaffLoginService $loginService) {}

    public function invite(string $code): Response
    {
        return Inertia::render('auth/staff-invite', [
            'isValid' => $this->loginService->findInvited($code) !== null,
            'inviteLink' => route('staff-invite', $code),
        ]);
    }

    public function editPassword(Request $request, string $token): Response
    {
        return Inertia::render('auth/reset-password', [
            'token' => $token,
            'email' => $request->string('email')->toString(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'isStaff' => true,
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ], ['password.confirmed' => 'The passwords don’t match.']);

        if (! $this->loginService->resetPassword($validated['email'], $validated['token'], $validated['password'])) {
            throw ValidationException::withMessages(['email' => 'This link has expired or was already used. Ask for a new one in the app.']);
        }

        return to_route('staff-password.done');
    }
}
