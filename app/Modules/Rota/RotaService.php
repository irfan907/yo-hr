<?php

namespace App\Modules\Rota;

use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\OffDay;
use App\Models\RotaWeek;
use App\Models\Shift;
use App\Models\Staff;
use App\Notifications\StaffAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RotaService
{
    private const WEEKS_IN_CALENDAR = 4;

    /** What staff see of a shift. */
    private const SHOWN_TO_STAFF = ['staff_id', 'location_id', 'day', 'starts_at', 'ends_at', 'planned_break_minutes', 'note'];

    /**
     * Add a shift, or change an existing one. It is visible to staff straight away
     * if its week is already published, unless it is still a copied draft.
     *
     * @param  array{staff_id: int, location_id: int, day: string, start: string, end: string, planned_break_minutes: int, note: string|null}  $details
     */
    public function saveShift(array $details, bool $allowOverlap, Shift $shift = new Shift): Shift
    {
        $this->refuseIfClockedIn($shift);

        [$startsAt, $endsAt] = $this->times($details['day'], $details['start'], $details['end']);
        $day = CarbonImmutable::parse($details['day']);
        $staff = Staff::query()->whereKey($details['staff_id'])->firstOrFail();
        $location = Location::query()->whereKey($details['location_id'])->firstOrFail();

        if ($problem = $this->reasonNotAllowed($staff, $location, $day)) {
            throw ValidationException::withMessages(['staff_id' => $problem]);
        }

        if ($details['planned_break_minutes'] >= $startsAt->diffInMinutes($endsAt)) {
            throw ValidationException::withMessages(['planned_break_minutes' => 'The break must be shorter than the shift.']);
        }

        $overlaps = $this->overlapping($staff, $startsAt, $endsAt, $shift->id);

        if ($overlaps->isNotEmpty() && ! $allowOverlap) {
            throw ValidationException::withMessages(['overlap' => $overlaps->map(fn (Shift $other) => $other->location_id === $location->id
                ? "{$staff->name} already works {$other->starts_at->format('H:i')} to {$other->ends_at->format('H:i')} on {$other->day->format('D j M')}."
                // Locations can have different managers, so say nothing about the other one's rota.
                : "{$staff->name} is already working elsewhere at this time.")->unique()->implode(' ')]);
        }

        $old = $shift->exists ? (clone $shift)->load(['staff', 'location']) : null;
        $before = $old?->published_at ? $old : null;
        $isVisible = (! $shift->exists || $shift->published_at) && $this->isPublished($location, $day);

        $shift->fill([
            'staff_id' => $staff->id,
            'location_id' => $location->id,
            'day' => $day,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'planned_break_minutes' => $details['planned_break_minutes'],
            'note' => $details['note'],
            'published_at' => $isVisible ? ($shift->published_at ?? now()) : null,
            // The notification about this change is enough if the shift starts within the hour.
            'start_reminded_at' => $isVisible && $startsAt->lte(now()->addHour()) ? now() : null,
        ])->save();
        $shift->setRelation('staff', $staff)->setRelation('location', $location);
        $this->logChange($old, $shift);
        $this->notifyAboutChange($before, $isVisible ? $shift : null);

        return $shift;
    }

    public function removeShift(Shift $shift): void
    {
        $this->refuseIfClockedIn($shift);
        $shift->delete();
        $this->logChange($shift, null);
        $this->notifyAboutChange($shift->published_at ? $shift : null, null);
    }

    /**
     * Save who changed the rota, for the location's History page.
     */
    private function logChange(?Shift $old, ?Shift $new): void
    {
        $oldValues = $old ? $this->valuesToLog($old) : null;
        $newValues = $new ? $this->valuesToLog($new) : null;
        $shift = $new ?? $old;

        if (! $shift || $oldValues === $newValues) {
            return;
        }

        $action = match (true) {
            $old === null => 'shift added',
            $new === null => 'shift removed',
            default => 'shift changed',
        };
        ChangeLog::record($shift, $action, $oldValues, $newValues, locationId: $shift->location_id);
    }

    /**
     * Local times and names as they were, so the history can still be read after the shift is gone.
     *
     * @return array<string, string|int|null>
     */
    private function valuesToLog(Shift $shift): array
    {
        return [
            'person' => $shift->staff->name,
            'day' => $shift->day->format('D j M Y'),
            'times' => "{$shift->starts_at->format('g:ia')} to {$shift->ends_at->format('g:ia')}",
            'break_minutes' => $shift->planned_break_minutes,
            'note' => $shift->note,
        ];
    }

    /**
     * Tell the people affected by a change to what staff can see.
     *
     * @param  Shift|null  $before  null if staff couldn't see it before
     * @param  Shift|null  $after  null if staff can't see it now
     */
    private function notifyAboutChange(?Shift $before, ?Shift $after): void
    {
        $isSamePerson = $before && $after && $before->staff_id === $after->staff_id;

        if ($before && ! $isSamePerson) {
            $before->staff->notify(new StaffAlert('Shift removed', $this->describe($before), 'rota'));
        }

        if ($after && (! $isSamePerson || $after->wasChanged(self::SHOWN_TO_STAFF))) {
            $after->staff->notify(new StaffAlert($isSamePerson ? 'Shift changed' : 'New shift', $this->describe($after), 'rota'));
        }
    }

    private function describe(Shift $shift): string
    {
        return "{$shift->day->format('D j M')}, {$shift->starts_at->format('g:ia')} to {$shift->ends_at->format('g:ia')} at {$shift->location->name}.";
    }

    /**
     * Off at one location. Another location can still plan a shift that day.
     */
    public function setOff(Staff $staff, Location $location, CarbonImmutable $day, bool $isOff): void
    {
        $offDay = OffDay::query()->where('location_id', $location->id)->where('staff_id', $staff->id)->whereDate('day', $day)->first();

        if ($isOff === ($offDay !== null)) {
            return;
        }

        if ($isOff && $location->shifts()->where('staff_id', $staff->id)->whereDate('day', $day)->exists()) {
            throw ValidationException::withMessages(['off' => "{$staff->name} has a shift that day. Remove it first."]);
        }

        $isOff
            ? $offDay = OffDay::query()->create(['location_id' => $location->id, 'staff_id' => $staff->id, 'day' => $day])
            : $offDay->delete();
        $values = ['person' => $staff->name, 'day' => $day->format('D j M Y')];
        ChangeLog::record($offDay, $isOff ? 'marked Off' : 'no longer Off', $isOff ? null : $values, $isOff ? $values : null, locationId: $location->id);
    }

    /**
     * Copy last week's shifts into this week as drafts, at the same local times.
     *
     * @return array{copied: int, skipped: list<string>}
     */
    public function copyLastWeek(CarbonImmutable $monday, Location $location): array
    {
        return DB::transaction(function () use ($monday, $location) {
            $lastWeek = Shift::query()
                ->inWeek($monday->subWeek())
                ->where('location_id', $location->id)
                ->with(['staff', 'location'])
                ->orderBy('starts_at')
                ->get();

            $copied = 0;
            $skipped = [];

            foreach ($lastWeek as $shift) {
                $day = $shift->day->addWeek();
                [$startsAt, $endsAt] = $this->times($day->toDateString(), $shift->starts_at->format('H:i'), $shift->ends_at->format('H:i'));

                $reason = $this->reasonNotAllowed($shift->staff, $shift->location, $day)
                    ?? ($this->overlapping($shift->staff, $startsAt, $endsAt)->isNotEmpty() ? "{$shift->staff->name} already has a shift at that time." : null);

                if ($reason) {
                    $skipped[] = "{$day->format('D j M')}, {$startsAt->format('H:i')} to {$endsAt->format('H:i')}: {$reason}";

                    continue;
                }

                Shift::query()->create([
                    ...$shift->only(['staff_id', 'location_id', 'planned_break_minutes', 'note']),
                    'day' => $day,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ]);
                $copied++;
            }

            if ($copied > 0) {
                ChangeLog::record($location, 'last week copied', null, ['week_of' => $monday->format('D j M Y'), 'shifts' => $copied], locationId: $location->id);
            }

            return ['copied' => $copied, 'skipped' => $skipped];
        });
    }

    /**
     * Show a location's week to staff, including any drafts added since it was last published.
     *
     * @return Collection<int, Shift> the shifts that were drafts until now
     */
    public function publish(Location $location, CarbonImmutable $monday): Collection
    {
        return DB::transaction(function () use ($location, $monday) {
            $week = RotaWeek::query()->where('location_id', $location->id)->whereDate('starts_on', $monday)->first()
                ?? new RotaWeek(['location_id' => $location->id, 'starts_on' => $monday]);
            $drafts = Shift::query()->inWeek($monday)->where('location_id', $location->id)->whereNull('published_at')->with('staff')->get();

            // The second half of a double-click.
            if ($week->exists && $drafts->isEmpty()) {
                return $drafts;
            }

            $week->fill(['published_at' => now()])->save();
            $drafts->each->update(['published_at' => now()]);
            ChangeLog::record($week, 'rota published', null, ['week_of' => $monday->format('D j M Y'), 'new_shifts' => $drafts->count()], locationId: $location->id);

            foreach ($drafts->groupBy('staff_id') as $shifts) {
                $count = $shifts->count() === 1 ? '1 new shift' : "{$shifts->count()} new shifts";
                $shifts->firstOrFail()->staff->notify(new StaffAlert('Your rota is ready', "{$count} at {$location->name}, week of {$monday->format('j M')}.", 'rota'));
            }

            return $drafts;
        });
    }

    /**
     * One person's published shifts for this week and the next three.
     *
     * @return list<array{starts_on: string, is_published: bool, unpublished_locations: list<string>, days: list<array<string, mixed>>}>
     */
    public function calendar(Staff $staff): array
    {
        $firstMonday = CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY);
        $lastSunday = $firstMonday->addWeeks(self::WEEKS_IN_CALENDAR)->subDay();

        $shifts = Shift::query()
            ->where('staff_id', $staff->id)
            ->whereNotNull('published_at')
            ->whereDate('day', '>=', $firstMonday)
            ->whereDate('day', '<=', $lastSunday)
            ->with('location')
            ->orderBy('starts_at')
            ->get()
            ->groupBy(fn (Shift $shift) => $shift->day->toDateString());
        $offDays = OffDay::query()
            ->where('staff_id', $staff->id)
            ->whereDate('day', '>=', $firstMonday)
            ->whereDate('day', '<=', $lastSunday)
            ->get();
        $locations = $staff->locations->where('is_active', true);
        $publishedWeeks = RotaWeek::query()->whereIn('location_id', $locations->pluck('id'))->whereDate('starts_on', '>=', $firstMonday)->get();

        $weeks = [];

        foreach (range(0, self::WEEKS_IN_CALENDAR - 1) as $weekNumber) {
            $monday = $firstMonday->addWeeks($weekNumber);
            $publishedIds = $publishedWeeks->filter(fn (RotaWeek $week) => $week->starts_on->isSameDay($monday))->pluck('location_id');
            $dates = array_map(fn (int $offset) => $monday->addDays($offset)->toDateString(), range(0, 6));
            $isPublished = $publishedIds->isNotEmpty() || $shifts->hasAny($dates);
            // Off only when every location that has published this week says so.
            $isOff = fn (string $date) => $publishedIds->isNotEmpty() && $publishedIds->diff(
                $offDays->filter(fn (OffDay $offDay) => $offDay->day->toDateString() === $date)->pluck('location_id'),
            )->isEmpty();

            $weeks[] = [
                'starts_on' => $monday->toDateString(),
                'is_published' => $isPublished,
                'unpublished_locations' => array_values($locations->whereNotIn('id', $publishedIds)->pluck('name')->all()),
                'days' => array_map(fn (string $date) => [
                    'day' => $date,
                    'is_off' => $isOff($date),
                    'shifts' => ($shifts->get($date) ?? collect())->map(fn (Shift $shift) => [
                        'id' => $shift->id,
                        'start' => $shift->starts_at->format('H:i'),
                        'end' => $shift->ends_at->format('H:i'),
                        'is_overnight' => $shift->isOvernight(),
                        'location' => $shift->location->name,
                        'planned_break_minutes' => $shift->planned_break_minutes,
                        'note' => $shift->note,
                    ])->values()->all(),
                ], $dates),
            ];
        }

        return $weeks;
    }

    /**
     * The planned time that would count towards pay: the shift less any unpaid break.
     */
    public function plannedMinutes(Shift $shift): int
    {
        $paidBreakMinutes = $shift->staff->payTypeOn($shift->day, $shift->location_id)?->paidBreakMinutesOn($shift->day) ?? 0;

        return $shift->lengthMinutes() - max(0, $shift->planned_break_minutes - $paidBreakMinutes);
    }

    /**
     * Shifts that haven't started and nobody has clocked in to.
     *
     * @return Collection<int, Shift>
     */
    public function futureShifts(Staff $staff, ?Location $location = null): Collection
    {
        return Shift::query()
            ->where('staff_id', $staff->id)
            ->where('starts_at', '>', now()->utc())
            ->whereDoesntHave('attendanceRecord')
            ->when($location, fn ($query) => $query->where('location_id', $location?->id))
            ->with(['staff', 'location'])
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Shifts someone could still work at a location: future ones, and published ones running now with no clock-in.
     *
     * @return Collection<int, Shift>
     */
    public function shiftsToCome(Location $location): Collection
    {
        return $location->shifts()
            ->where('ends_at', '>', now()->utc())
            ->where(fn (Builder $query) => $query->whereNotNull('published_at')->orWhere('starts_at', '>', now()->utc()))
            ->whereDoesntHave('attendanceRecord')
            ->with('staff')
            ->orderBy('starts_at')
            ->get();
    }

    public function removeFutureShifts(Staff $staff): void
    {
        $this->futureShifts($staff)->each($this->removeShift(...));
    }

    private function refuseIfClockedIn(Shift $shift): void
    {
        if ($shift->attendanceRecord()->exists()) {
            throw ValidationException::withMessages(['clocked_in' => "{$shift->staff->name} has clocked in, so this shift can’t be changed. Correct the attendance record instead."]);
        }
    }

    private function isPublished(Location $location, CarbonImmutable $day): bool
    {
        return RotaWeek::query()
            ->where('location_id', $location->id)
            ->whereDate('starts_on', $day->startOfWeek(CarbonImmutable::MONDAY))
            ->exists();
    }

    /**
     * An end earlier than the start is on the next day.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function times(string $day, string $start, string $end): array
    {
        if ($start === $end) {
            throw ValidationException::withMessages(['end' => 'The end time must be different from the start time.']);
        }

        $endDay = $end < $start ? CarbonImmutable::parse($day)->addDay()->toDateString() : $day;

        return [CarbonImmutable::parse("{$day} {$start}"), CarbonImmutable::parse("{$endDay} {$end}")];
    }

    private function reasonNotAllowed(Staff $staff, Location $location, CarbonImmutable $day): ?string
    {
        return match (true) {
            ! $staff->is_active => "{$staff->name} is inactive.",
            ! $location->is_active => "{$location->name} is inactive.",
            ! $staff->locations->contains($location) => "{$staff->name} is not assigned to {$location->name}.",
            OffDay::query()->where('location_id', $location->id)->where('staff_id', $staff->id)->whereDate('day', $day)->exists() => "{$staff->name} is marked Off that day.",
            default => null,
        };
    }

    /**
     * @return Collection<int, Shift>
     */
    private function overlapping(Staff $staff, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $exceptId = null): Collection
    {
        return Shift::query()
            ->where('staff_id', $staff->id)
            ->where('starts_at', '<', $endsAt->utc())
            ->where('ends_at', '>', $startsAt->utc())
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->with('location')
            ->orderBy('starts_at')
            ->get();
    }
}
