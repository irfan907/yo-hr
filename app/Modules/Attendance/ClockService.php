<?php

namespace App\Modules\Attendance;

use App\Enums\ClockMethod;
use App\Models\AttendanceBreak;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The clocking rules, shared by every way of clocking in. All times come from the server.
 */
class ClockService
{
    public function __construct(private RecordService $recordService) {}

    /** A phone this unsure of where it is can't pass or fail the check. */
    private const WORST_ACCURACY_METRES = 100;

    /** A shift starting this soon counts as today's, even just after midnight. */
    private const SOON_HOURS = 2;

    /**
     * Does nothing if the person is already clocked in, so a double tap makes one record.
     * A record left open after its planned finish doesn't stop the next shift.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     * @param  int|null  $locationId  the one they chose, or null to go by where they are
     */
    public function clockIn(Staff $staff, array $position, bool $withoutShift, ClockMethod $method, ?int $locationId = null): void
    {
        $this->startRecord($staff, $position, $withoutShift, $locationId, $method, isProvisional: false);
    }

    /**
     * For a request after the location check failed. The position may be missing.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     * @return AttendanceRecord|null null if the person was already clocked in
     */
    public function clockInProvisionally(Staff $staff, ?array $position, bool $withoutShift, ?int $locationId): ?AttendanceRecord
    {
        return $this->startRecord($staff, $position, $withoutShift, $locationId, ClockMethod::App, isProvisional: true);
    }

    /**
     * Does nothing if the person has already clocked out. An open break ends at the same moment.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position
     */
    public function clockOut(Staff $staff, array $position, ClockMethod $method): void
    {
        DB::transaction(function () use ($staff, $position, $method) {
            $record = $this->openRecord($staff);

            if (! $record) {
                return;
            }

            $this->checkPosition($record->location, $position);
            $this->finishRecord($record, $position, $method, isProvisional: false);

            if ($record->location->auto_approves_records) {
                $this->recordService->approveIfNothingToCheck($record->refresh());
            }
        });
    }

    /**
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     * @return AttendanceRecord|null null if the person had already clocked out
     */
    public function clockOutProvisionally(Staff $staff, ?array $position): ?AttendanceRecord
    {
        $record = $this->openRecord($staff);

        if ($record) {
            $this->finishRecord($record, $position, ClockMethod::App, isProvisional: true);
        }

        return $record;
    }

    public function isClockedIn(Staff $staff): bool
    {
        return $this->openRecord($staff) !== null;
    }

    public function startBreak(Staff $staff): void
    {
        try {
            $this->openRecord($staff)?->breaks()->create(['is_open' => true, 'started_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // Already on a break.
        }
    }

    public function endBreak(Staff $staff): void
    {
        $this->openRecord($staff)?->breaks()->where('is_open', true)->first()?->update(['is_open' => null, 'ended_at' => now()]);
    }

    /**
     * What the Home screen shows. The app doesn't work anything out itself.
     * While a finished shift is still open, `shift` is the next one if it can be started.
     *
     * @param  int|null  $locationId  the one they chose, to see only its shifts, or null for the next shift anywhere
     * @return array{situation: string, record: array<string, mixed>|null, shift: array<string, mixed>|null, location_id: int|null, locations: mixed}
     */
    public function home(Staff $staff, ?int $locationId = null): array
    {
        $locations = $staff->locations->where('is_active', true)->values();
        // Someone taken off a location may still have it chosen on their phone.
        $locationId = $locations->firstWhere('id', $locationId)?->id;
        $record = $this->openRecord($staff);
        $readyShift = $record && ! $this->isPastFinish($record) ? null : $this->shiftsReadyToStart($staff, $locationId)->first();
        $shift = $readyShift ?? ($record ? null : $this->nextShift($staff, $locationId));
        $finished = $record ? null : $this->finishedToday($staff);

        return [
            'situation' => match (true) {
                $record?->breaks->firstWhere('is_open', true) !== null => 'on_break',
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
            'location_id' => $locationId ?? $shift?->location_id,
            'locations' => $locations->map->only(['id', 'name']),
        ];
    }

    /**
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    private function startRecord(Staff $staff, ?array $position, bool $withoutShift, ?int $locationId, ClockMethod $method, bool $isProvisional): ?AttendanceRecord
    {
        $forgotten = $this->openRecord($staff);

        if ($forgotten && ! $this->isPastFinish($forgotten)) {
            return null;
        }

        $shifts = $this->shiftsReadyToStart($staff);
        $coverLocation = $this->coverLocation($staff, $shifts, $position, $locationId);
        $shift = $coverLocation ? null : $this->shiftToStart($shifts, $position, $locationId);

        if ($forgotten && ! $shift && ! $coverLocation) {
            return null;
        }

        // Choosing a location means only its own shifts can be too early.
        if (! $shift && (! $coverLocation || $locationId) && $upcoming = $this->upcomingShift($staff, $locationId)) {
            $this->refuse('too_early', "You can clock in from {$this->opensAt($upcoming)->format('g:ia')}.");
        }

        if (! $shift && ! $coverLocation && ! $withoutShift) {
            $this->refuse('no_shift', 'You have no shift to clock in to.');
        }

        $location = $shift->location ?? $coverLocation ?? $this->chooseLocation($staff->locations->where('is_active', true), $position, $locationId);

        if (! $isProvisional && $position) {
            $this->checkPosition($location, $position);
        }

        try {
            return DB::transaction(function () use ($staff, $forgotten, $shift, $location, $position, $method, $isProvisional) {
                // It keeps its missing clock-out, for the owner to correct.
                $forgotten?->breaks()->update(['is_open' => null]);
                $forgotten?->update(['is_open' => null]);

                return AttendanceRecord::query()->create([
                    'staff_id' => $staff->id,
                    'location_id' => $location->id,
                    'shift_id' => $shift?->id,
                    'day' => $shift->day ?? today(),
                    'is_open' => true,
                    'clocked_in_at' => now(),
                    'clocked_in_with' => $method,
                    'clock_in_distance_metres' => $this->distance($location, $position),
                    'is_clock_in_provisional' => $isProvisional,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The other half of a double tap got here first.
            return null;
        }
    }

    /**
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    private function finishRecord(AttendanceRecord $record, ?array $position, ClockMethod $method, bool $isProvisional): void
    {
        DB::transaction(function () use ($record, $position, $method, $isProvisional) {
            $this->endBreak($record->staff);
            $record->update([
                'is_open' => null,
                'clocked_out_at' => now(),
                'clocked_out_with' => $method,
                'clock_out_distance_metres' => $this->distance($record->location, $position),
                'is_clock_out_provisional' => $isProvisional,
            ]);
        });
    }

    public function openRecord(Staff $staff): ?AttendanceRecord
    {
        return AttendanceRecord::query()->where('staff_id', $staff->id)->where('is_open', true)->first();
    }

    /**
     * Without a shift there is no planned finish, so the person clocks out first.
     */
    private function isPastFinish(AttendanceRecord $record): bool
    {
        return $record->shift !== null && $record->shift->ends_at->lte(now());
    }

    private function finishedToday(Staff $staff): ?AttendanceRecord
    {
        return AttendanceRecord::query()
            ->where('staff_id', $staff->id)
            ->where('clocked_out_at', '>=', today()->utc())
            ->whereNull('rejected_at')
            ->orderByDesc('clocked_out_at')
            ->first();
    }

    /**
     * Published shifts that haven't finished and have no record yet.
     *
     * @return Builder<Shift>
     */
    private function shiftsToCome(Staff $staff, ?int $locationId = null): Builder
    {
        return Shift::query()
            ->where('staff_id', $staff->id)
            ->when($locationId, fn (Builder $query) => $query->where('location_id', $locationId))
            ->whereRelation('location', 'is_active', true)
            ->whereNotNull('published_at')
            ->where('ends_at', '>', now()->utc())
            ->whereDoesntHave('attendanceRecord')
            ->with('location')
            ->orderBy('starts_at');
    }

    /**
     * @return Collection<int, Shift>
     */
    private function shiftsReadyToStart(Staff $staff, ?int $locationId = null): Collection
    {
        // Each location has its own limit, so look as far ahead as any of them can.
        $latestStart = now()->addMinutes(Location::LONGEST_EARLY_CLOCK_IN_MINUTES);

        return $this->shiftsToCome($staff, $locationId)
            ->where('starts_at', '<=', $latestStart->utc())
            ->get()
            ->filter(fn (Shift $shift) => $this->opensAt($shift)->lte(now()))
            ->values();
    }

    /**
     * Someone whose shift is at one location but who is clearly working at another of theirs.
     * The record has no shift, so it is flagged Unscheduled for the owner to look at.
     *
     * @param  Collection<int, Shift>  $shifts  the ones they could start now
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    private function coverLocation(Staff $staff, Collection $shifts, ?array $position, ?int $locationId): ?Location
    {
        if ($shifts->isEmpty()) {
            return null;
        }

        $others = $staff->locations->where('is_active', true)->whereNotIn('id', $shifts->pluck('location_id'));

        if ($locationId !== null) {
            return $others->firstWhere('id', $locationId);
        }

        // If they could be where a shift is, that shift is the one to start.
        if ($position === null || $shifts->contains(fn (Shift $shift) => $this->distance($shift->location, $position) - $position['accuracy'] <= $shift->location->clock_in_distance_metres)) {
            return null;
        }

        return $others
            ->filter(fn (Location $location) => $position['accuracy'] <= max($location->clock_in_distance_metres, self::WORST_ACCURACY_METRES)
                && $this->distance($location, $position) <= $location->clock_in_distance_metres)
            ->sortBy(fn (Location $location) => $this->distance($location, $position))
            ->first();
    }

    /**
     * When shifts overlap, the one where the person is standing.
     *
     * @param  Collection<int, Shift>  $shifts
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    private function shiftToStart(Collection $shifts, ?array $position, ?int $locationId): ?Shift
    {
        if ($shifts->isEmpty()) {
            return null;
        }

        $location = $this->chooseLocation($shifts->pluck('location')->unique('id'), $position, $locationId);

        return $shifts->firstWhere('location_id', $location->id);
    }

    private function nextShift(Staff $staff, ?int $locationId = null): ?Shift
    {
        return $this->shiftsToCome($staff, $locationId)->first();
    }

    private function upcomingShift(Staff $staff, ?int $locationId): ?Shift
    {
        $shift = $this->nextShift($staff, $locationId);

        return $shift && $this->isUpcoming($shift) ? $shift : null;
    }

    private function isUpcoming(Shift $shift): bool
    {
        return $shift->starts_at->isToday() || $shift->starts_at->lte(now()->addHours(self::SOON_HOURS));
    }

    private function opensAt(Shift $shift): CarbonImmutable
    {
        return $shift->starts_at->subMinutes($shift->location->earliest_clock_in_minutes);
    }

    /**
     * The one they chose, the nearest, or the only one. Never a guess.
     *
     * @param  Collection<int, Location>|\Illuminate\Support\Collection<int, Location>  $locations
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    private function chooseLocation(\Illuminate\Support\Collection $locations, ?array $position, ?int $locationId): Location
    {
        if ($locations->isEmpty()) {
            $this->refuse('no_shift', 'You are not assigned to a location. Ask your manager.');
        }

        return match (true) {
            $locationId !== null => $locations->firstWhere('id', $locationId),
            $position !== null => $locations->sortBy(fn (Location $location) => $this->distance($location, $position))->first(),
            $locations->count() === 1 => $locations->first(),
            default => null,
        } ?? $this->refuse('location_id', 'Choose which location you are at.');
    }

    /**
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    private function distance(Location $location, ?array $position): ?int
    {
        return $position ? $location->distanceTo($position['latitude'], $position['longitude']) : null;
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
            'is_waiting' => $record->is_clock_in_provisional || $record->is_clock_out_provisional,
            'worked_minutes' => $record->workedMinutes(),
            'breaks' => $record->breaks->map(fn (AttendanceBreak $break) => [
                'start' => $break->started_at->format('H:i'),
                'end' => $break->ended_at?->format('H:i'),
                'minutes' => $break->minutes(),
            ]),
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
