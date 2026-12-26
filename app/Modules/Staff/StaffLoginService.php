<?php

namespace App\Modules\Staff;

use App\Models\Staff;
use App\Notifications\StaffInvite;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class StaffLoginService
{
    public const INVITE_DAYS = 7;

    /**
     * A new invite replaces the old one, which stops working.
     *
     * @return string the invite link, which is not saved and can't be shown again
     */
    public function invite(Staff $staff): string
    {
        if (! $staff->is_active) {
            throw ValidationException::withMessages(['invite' => 'Activate this person before inviting them.']);
        }

        if ($staff->joined_at) {
            throw ValidationException::withMessages(['invite' => 'This person has already joined. They can use “Forgot password” in the app.']);
        }

        $code = Str::random(40);
        $staff->forceFill([
            'invite_token_hash' => $this->hash($code),
            'invite_expires_at' => now()->addDays(self::INVITE_DAYS),
        ])->save();

        $link = route('staff-invite', $code);
        $staff->notify(new StaffInvite($link));

        return $link;
    }

    /**
     * The person an unused, unexpired invite belongs to.
     */
    public function findInvited(string $code): ?Staff
    {
        return Staff::query()
            ->where('invite_token_hash', $this->hash($code))
            ->where('invite_expires_at', '>', now())
            ->where('is_active', true)
            ->first();
    }

    public function acceptInvite(string $code, string $password): ?Staff
    {
        $staff = $this->findInvited($code);

        if (! $staff) {
            return null;
        }

        // Clearing the code only if it is still there means two quick taps can't both use it.
        $wasUnused = Staff::query()
            ->whereKey($staff->id)
            ->where('invite_token_hash', $this->hash($code))
            ->update(['invite_token_hash' => null, 'invite_expires_at' => null, 'joined_at' => now(), 'password' => Hash::make($password)]);

        return $wasUnused ? $staff->refresh() : null;
    }

    public function checkLogin(string $email, string $password): ?Staff
    {
        $staff = Staff::query()->firstWhere('email', Str::lower($email));

        return $staff?->is_active && $staff->password && Hash::check($password, $staff->password) ? $staff : null;
    }

    public function sendPasswordReset(string $email): void
    {
        $staff = Staff::query()->firstWhere('email', Str::lower($email));

        if (! $staff?->is_active || ! $staff->joined_at) {
            return;
        }

        Password::broker('staff')->sendResetLink(['email' => $staff->email]);
    }

    public function resetPassword(string $email, string $token, string $password): bool
    {
        $input = ['email' => Str::lower($email), 'token' => $token, 'password' => $password];

        $status = Password::broker('staff')->reset($input, function (Staff $staff, string $password) {
            $staff->forceFill(['password' => Hash::make($password)])->save();
            $this->endAccess($staff);
        });

        return $status === Password::PASSWORD_RESET;
    }

    /**
     * Sign the person out of the app on every phone.
     */
    public function endAccess(Staff $staff): void
    {
        $staff->tokens()->delete();
    }

    /**
     * A phone belongs to whoever signed in on it last, so nobody gets another person's notifications.
     */
    public function savePushToken(PersonalAccessToken $login, string $pushToken): void
    {
        PersonalAccessToken::query()->where('push_token', $pushToken)->whereKeyNot($login->id)->update(['push_token' => null]);
        $login->forceFill(['push_token' => $pushToken])->save();
    }

    private function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
