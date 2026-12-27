<?php

namespace App\Modules\Staff;

use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use App\Models\Staff;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Invites and login for the staff app.
 */
class StaffAppController extends Controller
{
    public function __construct(private StaffLoginService $loginService) {}

    public function brand(): JsonResponse
    {
        $settings = BusinessSetting::current();

        return response()->json([
            'name' => $settings->brand_name,
            'logo_url' => $settings->logoUrl(),
            'colour' => $settings->brand_colour,
            'text_colour' => $settings->brandTextColour(),
        ]);
    }

    public function showInvite(string $code): JsonResponse
    {
        $staff = $this->loginService->findInvited($code) ?? $this->refuseInvite();

        return response()->json($staff->only(['name', 'email']));
    }

    public function acceptInvite(Request $request, string $code): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', Password::default(), 'confirmed'],
            'device_name' => ['required', 'string', 'max:100'],
        ], ['password.confirmed' => 'The passwords don’t match.']);
        $staff = $this->loginService->acceptInvite($code, $validated['password']) ?? $this->refuseInvite();

        return $this->signIn($staff, $validated['device_name']);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);
        $staff = $this->loginService->checkLogin($validated['email'], $validated['password']);

        if (! $staff) {
            throw ValidationException::withMessages(['email' => 'The email or password is wrong.']);
        }

        return $this->signIn($staff, $validated['device_name']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $this->loginService->sendPasswordReset($request->validate(['email' => ['required', 'email']])['email']);

        // The same answer every time, so nobody can check which emails exist.
        return response()->json(['message' => 'If that email belongs to a staff login, a reset link is on its way.']);
    }

    public function me(#[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        return response()->json($staff->only(['name', 'email']));
    }

    /**
     * Where to send this phone's notifications.
     */
    public function savePushToken(Request $request, #[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $validated = $request->validate(['push_token' => ['required', 'string', 'max:255', 'regex:/^Expo(nent)?PushToken\[[^\]]+\]$/']]);
        $this->loginService->savePushToken($staff->currentAccessToken(), $validated['push_token']);

        return response()->json(status: 204);
    }

    public function logout(#[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $staff->currentAccessToken()->delete();

        return response()->json(status: 204);
    }

    private function signIn(Staff $staff, string $deviceName): JsonResponse
    {
        return response()->json([
            'token' => $staff->createToken($deviceName)->plainTextToken,
            'staff' => $staff->only(['name', 'email']),
        ]);
    }

    private function refuseInvite(): never
    {
        throw ValidationException::withMessages(['invite' => 'This invite has expired or was already used. Ask for a new one.']);
    }
}
