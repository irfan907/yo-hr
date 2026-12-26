<?php

namespace App\Modules\Rota;

use App\Models\Location;
use App\Models\OffDay;
use App\Models\Shift;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RotaService
{
    /**
     * Add a shift, or change an existing one.
     *
     * @param  array{staff_id: int, location_id: int, day: string, start: string, end: string, planned_break_minutes: int, note: string|null}  $details
     */
    public function saveShift(array $details, bool $allowOverlap, Shift $shift = new Shift): Shift
    {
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
            throw ValidationException::withMessages(['overlap' => $overlaps->map(fn (Shift $other) => sprintf(
                '%s already works %s to %s on %s at %s.',
                $staff->name,
                $other->starts_at->format('H:i'),
                $other->ends_at->format('H:i'),
                $other->day->format('D j M'),
                $other->location->name,
            ))->implode(' ')]);
        }

        $shift->fill([
            'staff_id' => $staff->id,
            'location_id' => $location->id,
            'day' => $day,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'planned_break_minutes' => $details['planned_break_minutes'],
            'note' => $details['note'],
        ])->save();

        return $shift;
    }

    public function removeShift(Shift $shift): void
    {
        $shift->delete();
    }

    public function setOff(Staff $staff, CarbonImmutable $day, bool $isOff): void
    {
        $offDay = OffDay::query()->where('staff_id', $staff->id)->whereDate('day', $day);

        if (! $isOff) {
            $offDay->delete();

            return;
        }

        if (Shift::query()->where('staff_id', $staff->id)->whereDate('day', $day)->exists()) {
            throw ValidationException::withMessages(['off' => "{$staff->name} has a shift that day. Remove it first."]);
        }

        if ($offDay->doesntExist()) {
            OffDay::query()->create(['staff_id' => $staff->id, 'day' => $day]);
        }
    }

    /**
     * Copy last week's shifts into this week, at the same local times.
     *
     * @return array{copied: int, skipped: list<string>}
     */
    public function copyLastWeek(CarbonImmutable $monday, ?int $locationId): array
    {
        return DB::transaction(function () use ($monday, $locationId) {
            $lastWeek = Shift::query()
                ->inWeek($monday->subWeek())
                ->when($locationId, fn ($query) => $query->where('location_id', $locationId))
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

            return ['copied' => $copied, 'skipped' => $skipped];
        });
    }

    /**
     * The planned time that would count towards pay: the shift less any unpaid break.
     */
    public function plannedMinutes(Shift $shift): int
    {
        $paidBreakMinutes = $shift->staff->payRateOn($shift->day)?->payType->paidBreakMinutesOn($shift->day) ?? 0;

        return $shift->lengthMinutes() - max(0, $shift->planned_break_minutes - $paidBreakMinutes);
    }

    /**
     * @return Collection<int, Shift>
     */
    public function futureShifts(?Staff $staff = null, ?Location $location = null): Collection
    {
        return Shift::query()
            ->where('starts_at', '>', now()->utc())
            ->when($staff, fn ($query) => $query->where('staff_id', $staff?->id))
            ->when($location, fn ($query) => $query->where('location_id', $location?->id))
            ->with(['staff', 'location'])
            ->orderBy('starts_at')
            ->get();
    }

    public function removeFutureShifts(Staff $staff): void
    {
        $this->futureShifts($staff)->each($this->removeShift(...));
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
            OffDay::query()->where('staff_id', $staff->id)->whereDate('day', $day)->exists() => "{$staff->name} is marked Off that day.",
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
