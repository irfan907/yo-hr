<?php

namespace App\Modules\Attendance;

use App\Models\AttendanceRecord;
use App\Models\BusinessSetting;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Clocking in and out from the staff app. All times come from the server.
 */
class ClockService
{
    /** A phone this unsure of where it is can't pass or fail the check. */
    private const WORST_ACCURACY_METRES = 100;

    /** A shift starting this soon counts as today's, even just after midnight. */
    private const SOON_HOURS = 2;

    /**
     * Does nothing if the person is already clocked in, so a double tap makes one record.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     */
    public function clockIn(Staff $staff, array $position, bool $withoutShift): void
    {
        if ($this->openRecord($staff)) {
            return;
        }

        $shift = $this->shiftToStart($staff, $position);

        if (! $shift && $upcoming = $this->upcomingShift($staff)) {
            $this->refuse('too_early', "You can clock in from {$this->opensAt($upcoming)->format('g:ia')}.");
        }

        if (! $shift && ! $withoutShift) {
            $this->refuse('no_shift', 'You have no shift to clock in to.');
        }

        $location = $shift->location ?? $this->nearest($staff->locations->where('is_active', true), $position)
            ?? $this->refuse('no_shift', 'You are not assigned to a location. Ask your manager.');
        $this->checkPosition($location, $position);

        try {
            AttendanceRecord::query()->create([
                'staff_id' => $staff->id,
                'location_id' => $location->id,
                'shift_id' => $shift?->id,
                'day' => $shift->day ?? today(),
                'is_open' => true,
                'clocked_in_at' => now(),
                'clock_in_distance_metres' => $location->distanceTo($position['latitude'], $position['longitude']),
            ]);
        } catch (UniqueConstraintViolationException) {
            // The other half of a double tap got here first.
        }
    }

    /**
     * Does nothing if the person has already clocked out.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     */
    public function clockOut(Staff $staff, array $position): void
    {
        $record = $this->openRecord($staff);

        if (! $record) {
            return;
        }

        $this->checkPosition($record->location, $position);
        $record->update([
            'is_open' => null,
            'clocked_out_at' => now(),
            'clock_out_distance_metres' => $record->location->distanceTo($position['latitude'], $position['longitude']),
        ]);
    }

    /**
     * What the Home screen shows. The app doesn't work anything out itself.
     *
     * @return array{situation: string, record: array<string, mixed>|null, shift: array<string, mixed>|null}
     */
    public function home(Staff $staff): array
    {
        $record = $this->openRecord($staff);
        $shift = $record ? null : ($this->shiftsReadyToStart($staff)->first() ?? $this->nextShift($staff));
        $finished = $record ? null : $this->finishedToday($staff);

        return [
            'situation' => match (true) {
                $record !== null => 'working',
                $shift && $this->opensAt($shift)->lte(now()) => 'ready',
                $shift && $this->isUpcoming($shift) => 'too_early',
                $finished !== null => 'finished',
                default => 'no_shift',
            },
            'record' => ($record ?? $finished) ? $this->describeRecord($record ?? $finished) : null,
            'shift' => $shift ? [
                ...$this->describeShift($shift),
                'day' => $shift->day->toDateString(),
                'location' => $shift->location->name,
                'opens_at' => $this->opensAt($shift)->format('H:i'),
            ] : null,
        ];
    }

    private function openRecord(Staff $staff): ?AttendanceRecord
    {
        return AttendanceRecord::query()->where('staff_id', $staff->id)->where('is_open', true)->first();
    }

    private function finishedToday(Staff $staff): ?AttendanceRecord
    {
        return AttendanceRecord::query()
            ->where('staff_id', $staff->id)
            ->where('clocked_out_at', '>=', today()->utc())
            ->orderByDesc('clocked_out_at')
            ->first();
    }

    /**
     * Published shifts that haven't finished and have no record yet.
     *
     * @return Builder<Shift>
     */
    private function shiftsToCome(Staff $staff): Builder
    {
        return Shift::query()
            ->where('staff_id', $staff->id)
            ->whereNotNull('published_at')
            ->where('ends_at', '>', now()->utc())
            ->whereDoesntHave('attendanceRecord')
            ->with('location')
            ->orderBy('starts_at');
    }

    /**
     * @return Collection<int, Shift>
     */
    private function shiftsReadyToStart(Staff $staff): Collection
    {
        $latestStart = now()->addMinutes(BusinessSetting::current()->earliest_clock_in_minutes);

        return $this->shiftsToCome($staff)->where('starts_at', '<=', $latestStart->utc())->get();
    }

    /**
     * When shifts overlap, the one where the person is standing.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     */
    private function shiftToStart(Staff $staff, array $position): ?Shift
    {
        $shifts = $this->shiftsReadyToStart($staff);
        $nearest = $this->nearest($shifts->pluck('location')->unique('id'), $position);

        return $shifts->firstWhere('location_id', $nearest?->id);
    }

    private function nextShift(Staff $staff): ?Shift
    {
        return $this->shiftsToCome($staff)->first();
    }

    private function upcomingShift(Staff $staff): ?Shift
    {
        $shift = $this->nextShift($staff);

        return $shift && $this->isUpcoming($shift) ? $shift : null;
    }

    private function isUpcoming(Shift $shift): bool
    {
        return $shift->starts_at->isToday() || $shift->starts_at->lte(now()->addHours(self::SOON_HOURS));
    }

    private function opensAt(Shift $shift): CarbonImmutable
    {
        return $shift->starts_at->subMinutes(BusinessSetting::current()->earliest_clock_in_minutes);
    }

    /**
     * @param  iterable<Location>  $locations
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     */
    private function nearest(iterable $locations, array $position): ?Location
    {
        return collect($locations)->sortBy(fn (Location $location) => $location->distanceTo($position['latitude'], $position['longitude']))->first();
    }

    /**
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     */
    private function checkPosition(Location $location, array $position): void
    {
        $distance = $location->distanceTo($position['latitude'], $position['longitude']);
        $allowed = $location->clock_in_distance_metres;

        if ($position['accuracy'] > max($allowed, self::WORST_ACCURACY_METRES) && $distance - $position['accuracy'] <= $allowed) {
            $this->refuse('inaccurate', 'Your phone isn’t sure where you are. Move near a window or outside.');
        }

        if ($distance > $allowed) {
            $howFar = $distance < 1000 ? "{$distance} metres" : round($distance / 1000, 1).' km';
            $this->refuse('too_far', "You are {$howFar} from {$location->name}. You need to be within {$allowed} metres.");
        }
    }

    /**
     * The key tells the app which problem it is.
     */
    private function refuse(string $problem, string $message): never
    {
        throw ValidationException::withMessages([$problem => $message]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeRecord(AttendanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'location' => $record->location->name,
            'shift' => $record->shift ? $this->describeShift($record->shift) : null,
            'clocked_in' => $record->clocked_in_at->format('H:i'),
            'clocked_out' => $record->clocked_out_at?->format('H:i'),
            'worked_minutes' => (int) $record->clocked_in_at->diffInMinutes($record->clocked_out_at ?? now()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeShift(Shift $shift): array
    {
        return [
            'start' => $shift->starts_at->format('H:i'),
            'end' => $shift->ends_at->format('H:i'),
            'is_overnight' => $shift->isOvernight(),
            'planned_break_minutes' => $shift->planned_break_minutes,
            'note' => $shift->note,
        ];
    }
}
