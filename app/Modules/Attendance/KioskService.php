<?php

namespace App\Modules\Attendance;

use App\Enums\KioskAction;
use App\Models\AttendancePhoto;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Staff;
use App\Modules\Staff\StaffLoginService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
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
     * @return string the token for the tablet to keep, which is not saved here
     */
    public function setUp(Location $location): string
    {
        if (! $location->is_active) {
            throw ValidationException::withMessages(['kiosk' => 'Activate this location first.']);
        }

        $token = Str::random(40);
        Kiosk::query()->create(['location_id' => $location->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    public function find(mixed $token): ?Kiosk
    {
        return is_string($token)
            ? Kiosk::query()->where('token_hash', hash('sha256', $token))->whereRelation('location', 'is_active', true)->with('location')->first()
            : null;
    }

    /**
     * Too many wrong PINs lock this tablet for a few minutes, so PINs can't be guessed.
     */
    public function findStaff(Kiosk $kiosk, string $pin): Staff
    {
        $limit = "kiosk-pin:{$kiosk->id}";

        if (RateLimiter::tooManyAttempts($limit, self::WRONG_PINS_ALLOWED)) {
            throw ValidationException::withMessages(['pin' => 'Too many wrong PINs. Try again in '.ceil(RateLimiter::availableIn($limit) / 60).' min.']);
        }

        $staff = $this->loginService->findByPin($pin);

        if (! $staff) {
            RateLimiter::hit($limit, self::LOCKED_SECONDS);

            throw ValidationException::withMessages(['pin' => 'That PIN is wrong. Try again.']);
        }

        return $staff;
    }

    /**
     * Does nothing if it was already done, so a double tap is safe.
     */
    public function clock(Kiosk $kiosk, Staff $staff, KioskAction $action, UploadedFile $photo, bool $withoutShift): void
    {
        // The tablet stays at its location, so that is where the person is.
        $position = [...$kiosk->location->only(['latitude', 'longitude']), 'accuracy' => 0.0];

        DB::transaction(function () use ($staff, $action, $photo, $withoutShift, $position) {
            $before = $this->clockService->openRecord($staff);

            match ($action) {
                KioskAction::ClockIn => $this->clockService->clockIn($staff, $position, $withoutShift),
                KioskAction::ClockOut => $this->clockService->clockOut($staff, $position),
                KioskAction::StartBreak => $this->clockService->startBreak($staff),
                KioskAction::EndBreak => $this->clockService->endBreak($staff),
            };

            $record = $action === KioskAction::ClockIn ? $this->clockService->openRecord($staff) : $before;

            if (! $record || ($action === KioskAction::ClockIn && $record->is($before))) {
                return;
            }

            $path = $photo->store('attendance-photos', AttendancePhoto::DISK) ?: throw new RuntimeException('Could not save the photo.');
            $record->photos()->create(['action' => $action, 'path' => $path, 'taken_at' => now()]);
        });
    }

    /**
     * Delete the photos of every record in these days, rejected ones too. This can't be undone.
     */
    public function deletePhotos(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $this->deleteEach(AttendancePhoto::query()
            ->whereRelation('attendanceRecord', fn ($query) => $query->whereDate('day', '>=', $from)->whereDate('day', '<=', $to))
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
