<?php

namespace App\Modules\Attendance;

use App\Enums\AttendanceFlag;
use App\Enums\RecordStatus;
use App\Models\AttendanceBreak;
use App\Models\AttendanceRecord;
use App\Models\BusinessSetting;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the owner sees: flags, statuses and the attendance list.
 */
class AttendanceService
{
    private const FINISHED_LATE_AFTER_MINUTES = 15;

    private const UNSCHEDULED_LIMIT_HOURS = 12;

    /**
     * Every record in these days, plus shifts nobody turned up for.
     *
     * @param  array{staff?: int|null, location?: int|null}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function list(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): Collection
    {
        $matching = fn (Builder $query) => $query
            ->whereDate('day', '>=', $from)
            ->whereDate('day', '<=', $to)
            ->when($filters['staff'] ?? null, fn (Builder $query, int $id) => $query->where('staff_id', $id))
            ->when($filters['location'] ?? null, fn (Builder $query, int $id) => $query->where('location_id', $id))
            ->with(['staff', 'location']);

        $records = AttendanceRecord::query()->tap($matching)->with(['shift', 'breaks'])->get();
        $absences = $this->absences()->tap($matching)->get();

        return $records->toBase()->map($this->describe(...))
            ->concat($absences->map($this->describeAbsence(...)))
            ->sortBy([['day', 'asc'], ['sort_time', 'asc'], ['staff', 'asc']])
            ->values();
    }

    /**
     * Who is here, who should be, and who is still to come.
     *
     * @return array<string, Collection<int, array<string, mixed>>>
     */
    public function today(?int $locationId): array
    {
        $atLocation = fn (Builder $query) => $query
            ->when($locationId, fn (Builder $query) => $query->where('location_id', $locationId))
            ->with(['staff', 'location']);

        // Night shifts from yesterday are here because they are still open.
        [$onBreak, $working] = AttendanceRecord::query()
            ->tap($atLocation)
            ->where('is_open', true)
            ->with(['shift', 'breaks'])
            ->orderBy('clocked_in_at')
            ->get()
            ->filter(fn (AttendanceRecord $record) => $this->status($record) === RecordStatus::Open)
            ->map($this->describe(...))
            ->toBase()
            ->partition(fn (array $record) => $record['is_on_break']);

        $notClockedIn = Shift::query()
            ->tap($atLocation)
            ->whereNotNull('published_at')
            ->where('starts_at', '<', today()->addDay()->utc())
            ->where('ends_at', '>=', today()->utc())
            ->whereDoesntHave('attendanceRecord')
            ->orderBy('starts_at')
            ->get()
            ->toBase();
        $lateFrom = now()->startOfMinute()->subMinutes(BusinessSetting::current()->late_after_minutes);
        [$finished, $current] = $notClockedIn->partition(fn (Shift $shift) => $shift->ends_at->lte(now()));
        [$late, $due] = $current->partition(fn (Shift $shift) => $shift->starts_at->lt($lateFrom));

        return [
            'working' => $working->values(),
            'on_break' => $onBreak->values(),
            'late' => $late->values()->map($this->describeAbsence(...)),
            'not_arrived' => $finished->values()->map($this->describeAbsence(...)),
            'due_later' => $due->values()->map($this->describeAbsence(...)),
        ];
    }

    /**
     * Finished or incomplete records the owner should look at, oldest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function toCheck(?int $locationId): Collection
    {
        return AttendanceRecord::query()
            ->when($locationId, fn (Builder $query) => $query->where('location_id', $locationId))
            ->with(['staff', 'location', 'shift', 'breaks'])
            ->orderBy('clocked_in_at')
            ->get()
            ->filter(fn (AttendanceRecord $record) => $this->status($record) !== RecordStatus::Open && $this->flags($record) !== [])
            ->toBase()
            ->map($this->describe(...))
            ->values();
    }

    /**
     * Flags are worked out each time, so correcting a time also clears its flag.
     *
     * @return list<AttendanceFlag>
     */
    public function flags(AttendanceRecord $record): array
    {
        $shift = $record->shift;
        $clockedIn = $record->clocked_in_at->startOfMinute();
        $clockedOut = $record->clocked_out_at?->startOfMinute();

        $values = array_keys(array_filter([
            AttendanceFlag::EarlyStart->value => $shift && $clockedIn->lt($shift->starts_at),
            AttendanceFlag::Late->value => $shift && $clockedIn->gt($shift->starts_at->addMinutes(BusinessSetting::current()->late_after_minutes)),
            AttendanceFlag::LeftEarly->value => $shift && $clockedOut?->lt($shift->ends_at),
            AttendanceFlag::FinishedLate->value => $shift && $clockedOut?->gt($shift->ends_at->addMinutes(self::FINISHED_LATE_AFTER_MINUTES)),
            AttendanceFlag::MissedClockOut->value => ($record->clocked_out_at ?? now())->gte($this->clockOutLimit($record)),
            AttendanceFlag::BreakNotRecorded->value => $shift && $clockedOut && $shift->planned_break_minutes > 0 && $record->breaks->isEmpty(),
            AttendanceFlag::Unscheduled->value => $shift === null,
        ]));

        return array_map(AttendanceFlag::from(...), $values);
    }

    public function status(AttendanceRecord $record): RecordStatus
    {
        return match (true) {
            $record->clocked_out_at !== null => RecordStatus::Ready,
            $record->is_open && now()->lt($this->clockOutLimit($record)) => RecordStatus::Open,
            default => RecordStatus::Incomplete,
        };
    }

    /**
     * After this, a missing clock-out is flagged.
     */
    private function clockOutLimit(AttendanceRecord $record): CarbonImmutable
    {
        return $record->shift
            ? $record->shift->ends_at->addMinutes(BusinessSetting::current()->missed_clock_out_minutes)
            : $record->clocked_in_at->addHours(self::UNSCHEDULED_LIMIT_HOURS);
    }

    /**
     * Published shifts that finished without a clock-in.
     *
     * @return Builder<Shift>
     */
    private function absences(): Builder
    {
        return Shift::query()
            ->whereNotNull('published_at')
            ->where('ends_at', '<=', now()->utc())
            ->whereDoesntHave('attendanceRecord');
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(AttendanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'shift_id' => $record->shift_id,
            'day' => $record->day->toDateString(),
            'sort_time' => $record->clocked_in_at->utc()->toDateTimeString(),
            'staff' => $record->staff->name,
            'location' => $record->location->name,
            'planned' => $this->describePlanned($record->shift),
            'clocked_in' => $record->clocked_in_at->format('H:i'),
            'clocked_out' => $record->clocked_out_at?->format('H:i'),
            'ends_next_day' => $record->clocked_out_at !== null && ! $record->clocked_out_at->isSameDay($record->clocked_in_at),
            'is_on_break' => $record->breaks->contains('is_open', true),
            'break_minutes' => $record->breakMinutes(),
            'breaks' => $record->breaks->map(fn (AttendanceBreak $break) => [
                'start' => $break->started_at->format('H:i'),
                'end' => $break->ended_at?->format('H:i'),
            ]),
            'flags' => $this->describeFlags($this->flags($record)),
            'status' => ['value' => $this->status($record)->value, 'label' => $this->status($record)->label()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeAbsence(Shift $shift): array
    {
        return [
            'id' => null,
            'shift_id' => $shift->id,
            'day' => $shift->day->toDateString(),
            'sort_time' => $shift->starts_at->utc()->toDateTimeString(),
            'staff' => $shift->staff->name,
            'location' => $shift->location->name,
            'planned' => $this->describePlanned($shift),
            'clocked_in' => null,
            'clocked_out' => null,
            'ends_next_day' => false,
            'is_on_break' => false,
            'break_minutes' => 0,
            'breaks' => [],
            'flags' => $this->describeFlags([AttendanceFlag::Absent]),
            'status' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describePlanned(?Shift $shift): ?array
    {
        return $shift ? [
            'start' => $shift->starts_at->format('H:i'),
            'end' => $shift->ends_at->format('H:i'),
            'is_overnight' => $shift->isOvernight(),
            'break_minutes' => $shift->planned_break_minutes,
        ] : null;
    }

    /**
     * @param  list<AttendanceFlag>  $flags
     * @return list<array{value: string, label: string}>
     */
    private function describeFlags(array $flags): array
    {
        return array_map(fn (AttendanceFlag $flag) => ['value' => $flag->value, 'label' => $flag->label()], $flags);
    }
}
