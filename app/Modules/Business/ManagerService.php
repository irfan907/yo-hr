<?php

namespace App\Modules\Business;

use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\User;
use App\Notifications\ManagerInvite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin logins the owner gives to managers. What they can do is in User and the gates in AppServiceProvider.
 */
class ManagerService
{
    public const INVITE_DAYS = 7;

    /**
     * @param  array{name: string, email: string, can_manage_pay: bool, auto_approves_own_hours: bool, staff_id: int|null}  $details
     * @param  list<int>  $locationIds  none ends their access, and their name stays in the history
     */
    public function save(User $manager, array $details, array $locationIds): void
    {
        $old = $manager->exists ? $this->describe($manager) : null;

        DB::transaction(function () use ($manager, $details, $locationIds, $old) {
            if ($old === null) {
                // Nobody knows this one. They choose their own from the invite.
                $manager->password = Str::random(60);
            }

            $manager->forceFill($details);
            // The same email is the same person, even if the owner didn't say so.
            $manager->staff_id = $manager->ownStaffId();

            // The invite went to the old address, which may be someone else's.
            if ($manager->isDirty('email') && $manager->joined_at === null) {
                $manager->forceFill(['invite_token_hash' => null, 'invite_expires_at' => null]);
            }

            $manager->save();
            $manager->locations()->sync($locationIds);
            $new = $this->describe($manager->unsetRelation('locations'));

            if ($new !== $old) {
                ChangeLog::record($manager, $old ? 'manager changed' : 'manager added', $old, $new);
            }
        });
    }

    /**
     * A new invite replaces the old one, which stops working.
     *
     * @return string the invite link, which is not saved and can't be shown again
     */
    public function invite(User $manager): string
    {
        if ($manager->joined_at) {
            throw ValidationException::withMessages(['invite' => 'This manager has already joined. They can use “Forgot password” on the login page.']);
        }

        $code = Str::random(40);
        $manager->forceFill(['invite_token_hash' => $this->hash($code), 'invite_expires_at' => now()->addDays(self::INVITE_DAYS)])->save();
        $link = route('manager-invite', $code);
        $manager->notify(new ManagerInvite($link));

        return $link;
    }

    /**
     * The manager an unused, unexpired invite belongs to.
     */
    public function findInvited(string $code): ?User
    {
        return User::query()->where('invite_token_hash', $this->hash($code))->where('invite_expires_at', '>', now()->utc())->first();
    }

    public function acceptInvite(string $code, string $password): bool
    {
        $manager = $this->findInvited($code);
        $manager?->setPassword($password);

        return $manager !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(User $manager): array
    {
        return [
            ...$manager->only(['name', 'email', 'can_manage_pay', 'auto_approves_own_hours', 'staff_id']),
            'locations' => $manager->locations->map(fn (Location $location) => $location->name)->all(),
        ];
    }

    private function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
