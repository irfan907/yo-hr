<?php

namespace App\Modules\Attendance;

use App\Enums\ClockMethod;
use App\Enums\KioskAction;
use App\Models\AttendancePhoto;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Staff;
use App\Modules\Staff\StaffLoginService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Clocking in on a shared tablet with a PIN. ClockService has the clocking rules, as for the phone app.
 */
class KioskService
{
    private const WRONG_PINS_ALLOWED = 10;

    private const LOCKED_SECONDS = 300;

    private const KEEP_PHOTOS_DAYS = 90;

    public function __construct(private ClockService $clockService, private StaffLoginService $loginService) {}

    /**
     * Where this person can turn kiosk mode on.
     *
     * @return Collection<int, Location>
     */
    public function locations(Staff $account): Collection
    {
        return $account->locations()->where('is_active', true)->get();
    }

    /**
     * The tablet they are signed in on becomes a kiosk, or moves to another location.
     */
    public function turnOn(Staff $account, int $locationId): Kiosk
    {
        $problem = match (true) {
            ! $account->can_use_kiosk_mode => 'You don’t have permission to use kiosk mode. Ask your manager.',
            $account->kiosk_pin_hash === null => 'You need a PIN to get out of kiosk mode. Ask your manager for one first.',
            ! $this->locations($account)->contains($locationId) => 'Choose one of your locations.',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['kiosk' => $problem]);
        }

        $login = $account->currentAccessToken();
        // Nobody's own notifications belong on a shared tablet. The app sends its address again afterwards.
        $this->loginService->forgetPushToken($login);

        return Kiosk::query()->updateOrCreate(['personal_access_token_id' => $login->id], ['location_id' => $locationId]);
    }

    /**
     * Only the PIN of the account the tablet is signed in with works. Safe to repeat if the answer got lost.
     */
    public function turnOff(Staff $account, string $pin): void
    {
        if (! $this->findStaff($account, $pin)->is($account)) {
            $this->refuseWrongPin($account, "Only {$account->name}’s PIN can turn off kiosk mode.");
        }

        Kiosk::query()->where('personal_access_token_id', $account->currentAccessToken()->id)->delete();
    }

    /**
     * The kiosk this request comes from.
     */
    public function find(Staff $account): Kiosk
    {
        return Kiosk::query()
            ->where('personal_access_token_id', $account->currentAccessToken()->id)
            ->whereRelation('location', 'is_active', true)
            ->with('location')
            ->first() ?? throw ValidationException::withMessages(['kiosk' => 'This tablet isn’t set up for a location any more. Exit kiosk mode and turn it on again.']);
    }

    /**
     * Too many wrong PINs lock this tablet for a few minutes, so PINs can't be guessed.
     */
    public function findStaff(Staff $account, string $pin): Staff
    {
        $limit = $this->pinLimit($account);

        if (RateLimiter::tooManyAttempts($limit, self::WRONG_PINS_ALLOWED)) {
            throw ValidationException::withMessages(['pin' => 'Too many wrong PINs. Try again in '.ceil(RateLimiter::availableIn($limit) / 60).' min.']);
        }

        return $this->loginService->findByPin($pin) ?? $this->refuseWrongPin($account, 'That PIN is wrong. Try again.');
    }

    private function refuseWrongPin(Staff $account, string $message): never
    {
        RateLimiter::hit($this->pinLimit($account), self::LOCKED_SECONDS);

        throw ValidationException::withMessages(['pin' => $message]);
    }

    private function pinLimit(Staff $account): string
    {
        return "kiosk-pin:{$account->currentAccessToken()->id}";
    }

    /**
     * Does nothing if it was already done, so a double tap is safe.
     *
     * @param  string|null  $photo  the JPEG itself, or null when photos are turned off
     */
    public function clock(Kiosk $kiosk, Staff $staff, KioskAction $action, ?string $photo, bool $withoutShift): void
    {
        // The tablet stays at its location, so that is where the person is.
        $position = [...$kiosk->location->only(['latitude', 'longitude']), 'accuracy' => 0.0];

        DB::transaction(function () use ($kiosk, $staff, $action, $photo, $withoutShift, $position) {
            $before = $this->clockService->openRecord($staff);

            match ($action) {
                KioskAction::ClockIn => $this->clockService->clockIn($staff, $position, $withoutShift, ClockMethod::Kiosk, $this->locationId($kiosk, $staff)),
                KioskAction::ClockOut => $this->clockService->clockOut($staff, $position, ClockMethod::Kiosk),
                KioskAction::StartBreak => $this->clockService->startBreak($staff),
                KioskAction::EndBreak => $this->clockService->endBreak($staff),
            };

            $record = $action === KioskAction::ClockIn ? $this->clockService->openRecord($staff) : $before;

            if ($photo === null || ! $record || ($action === KioskAction::ClockIn && $record->is($before))) {
                return;
            }

            $path = 'attendance-photos/'.Str::random(40).'.jpg';

            if (! Storage::disk(AttendancePhoto::DISK)->put($path, $photo)) {
                throw new RuntimeException('Could not save the photo.');
            }

            $record->photos()->create(['action' => $action, 'path' => $path, 'taken_at' => now()]);
        });
    }

    /**
     * As if they chose the kiosk's location, so a shift elsewhere doesn't count.
     * Null for someone who doesn't work there, who is told how far away they are.
     */
    private function locationId(Kiosk $kiosk, Staff $staff): ?int
    {
        return $staff->locations->contains($kiosk->location) ? $kiosk->location_id : null;
    }

    /**
     * Delete the photos of a location's records in these days, rejected ones too. This can't be undone.
     */
    public function deletePhotos(Location $location, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $this->deleteEach(AttendancePhoto::query()
            ->whereRelation('attendanceRecord', fn ($query) => $query->where('location_id', $location->id)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to))
            ->get());
    }

    /**
     * For photos whose payroll was never finalised.
     */
    public function deleteOldPhotos(): int
    {
        return $this->deleteEach(AttendancePhoto::query()->where('taken_at', '<', now()->subDays(self::KEEP_PHOTOS_DAYS)->utc())->get());
    }

    /**
     * @param  Collection<int, AttendancePhoto>  $photos
     */
    private function deleteEach(Collection $photos): int
    {
        foreach ($photos as $photo) {
            $disk = Storage::disk(AttendancePhoto::DISK);
            $disk->delete($photo->path);

            // Keep the row if the file is still there, so it isn't forgotten.
            if ($disk->exists($photo->path)) {
                throw new RuntimeException("Could not delete the photo {$photo->path}.");
            }

            $photo->delete();
        }

        return $photos->count();
    }
}
