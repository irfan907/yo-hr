<?php

namespace App\Modules\Attendance;

use App\Enums\AttendanceFlag;
use App\Enums\RecordStatus;
use App\Enums\RequestStatus;
use App\Models\AttendanceBreak;
use App\Models\AttendancePhoto;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Modules\Pay\PayService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What people see: flags, statuses, Today, the attendance list, one record's page and My hours.
 * Changing a record is in RecordService.
 */
class AttendanceService
{
    private const FINISHED_LATE_AFTER_MINUTES = 15;

    private const UNSCHEDULED_LIMIT_HOURS = 12;

    /** Everything needed to describe a record and count its hours. */
    private const RECORD_DETAILS = ['staff.payHistory.payType.paidBreakRules', 'staff.payHistory.payType.payRates', 'location', 'shift', 'breaks'];

    public function __construct(private PayService $payService) {}

    /**
     * Every record at a location in these days, plus shifts nobody turned up for.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function list(CarbonImmutable $from, CarbonImmutable $to, Location $location, ?int $staffId = null): Collection
    {
        $matching = fn (Builder $query) => $query
            ->where('location_id', $location->id)
            ->whereDate('day', '>=', $from)
            ->whereDate('day', '<=', $to)
            ->when($staffId, fn (Builder $query) => $query->where('staff_id', $staffId));

        $records = AttendanceRecord::query()->tap($matching)->with(self::RECORD_DETAILS)->get();
        $absences = $this->absences()->tap($matching)->with(['staff', 'location'])->get();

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
    public function today(Location $location): array
    {
        $atLocation = fn (Builder $query) => $query->where('location_id', $location->id);

        // Night shifts from yesterday are here because they are still open.
        [$onBreak, $working] = AttendanceRecord::query()
            ->tap($atLocation)
            ->where('is_open', true)
            ->with(self::RECORD_DETAILS)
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
            ->with(['staff', 'location'])
            ->orderBy('starts_at')
            ->get()
            ->toBase();
        $lateFrom = now()->startOfMinute()->subMinutes($location->late_after_minutes);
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
     * Requests waiting for an answer, oldest first.
     *
     * @return Collection<int, covariant array<string, mixed>>
     */
    public function openRequests(Location $location): Collection
    {
        return StaffRequest::query()
            ->at($location)
            ->where('status', RequestStatus::Waiting)
            ->with(['staff', 'attendanceRecord' => self::RECORD_DETAILS])
            ->oldest('id')
            ->get()
            ->toBase()
            ->map(fn (StaffRequest $request) => [
                ...$request->only(['id', 'staff_id', 'time', 'message']),
                'type' => $request->type->label(),
                'sets_time' => $request->type->setsTime(),
                'staff' => $request->staff->name,
                'day' => $request->day->toDateString(),
                'record' => $request->attendanceRecord ? $this->describe($request->attendanceRecord) : null,
            ]);
    }

    /**
     * Finished or incomplete records the owner should look at, oldest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function toCheck(Location $location): Collection
    {
        return AttendanceRecord::query()
            ->where('location_id', $location->id)
            ->whereNull('approved_at')
            ->with(self::RECORD_DETAILS)
            ->orderBy('clocked_in_at')
            ->get()
            ->filter(fn (AttendanceRecord $record) => $this->status($record) !== RecordStatus::Open && $this->openFlags($record) !== [])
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
        if ($record->rejected_at) {
            return [];
        }

        $shift = $record->shift;
        $clockedIn = $record->clocked_in_at->startOfMinute();
        $clockedOut = $record->clocked_out_at?->startOfMinute();

        $values = array_keys(array_filter([
            AttendanceFlag::EarlyStart->value => $shift && $clockedIn->lt($shift->starts_at),
            AttendanceFlag::Late->value => $shift && $clockedIn->gt($shift->starts_at->addMinutes($record->location->late_after_minutes)),
            AttendanceFlag::LeftEarly->value => $shift && $clockedOut?->lt($shift->ends_at),
            AttendanceFlag::FinishedLate->value => $shift && $clockedOut?->gt($shift->ends_at->addMinutes(self::FINISHED_LATE_AFTER_MINUTES)),
            AttendanceFlag::MissedClockOut->value => ($record->clocked_out_at ?? now())->gte($this->clockOutLimit($record)),
            AttendanceFlag::BreakNotRecorded->value => $shift && $clockedOut && $shift->planned_break_minutes > 0 && $record->breaks->isEmpty(),
            AttendanceFlag::Unscheduled->value => $shift === null,
            AttendanceFlag::LocationNotConfirmed->value => $record->is_clock_in_provisional || $record->is_clock_out_provisional,
        ]));

        return array_map(AttendanceFlag::from(...), $values);
    }

    /**
     * Flags the owner still has to look at. An answered early start is settled.
     *
     * @return list<AttendanceFlag>
     */
    public function openFlags(AttendanceRecord $record): array
    {
        if ($record->approved_at) {
            return [];
        }

        return array_values(array_filter(
            $this->flags($record),
            fn (AttendanceFlag $flag) => $flag !== AttendanceFlag::EarlyStart || $record->counts_early_start === null,
        ));
    }

    /**
     * Records with something to look at must be opened first.
     */
    public function canApproveFromList(AttendanceRecord $record): bool
    {
        return $this->approvalProblem($record) === null && $this->openFlags($record) === [];
    }

    /**
     * Why this record can't be approved yet, if it can't.
     */
    public function approvalProblem(AttendanceRecord $record): ?string
    {
        return match (true) {
            $this->status($record) !== RecordStatus::Ready => 'Only a finished record can be approved.',
            $record->breaks->contains('ended_at', null) => 'Add the end of the break first.',
            $record->is_clock_in_provisional || $record->is_clock_out_provisional => 'Answer the location request first.',
            $record->earlyMinutes() > 0 && $record->counts_early_start === null => 'Say whether the early start counts first.',
            default => null,
        };
    }

    public function status(AttendanceRecord $record): RecordStatus
    {
        return match (true) {
            $record->rejected_at !== null => RecordStatus::Rejected,
            $record->approved_at !== null => RecordStatus::Approved,
            $record->clocked_out_at !== null => RecordStatus::Ready,
            $record->is_open && now()->lt($this->clockOutLimit($record)) => RecordStatus::Open,
            default => RecordStatus::Incomplete,
        };
    }

    /**
     * Changes when anything that decides the hours does. Pages send it back, so nobody approves or replaces times they haven't seen.
     */
    public function version(AttendanceRecord $record): string
    {
        return md5((string) json_encode([
            $record->clocked_in_at->getTimestamp(),
            $record->clocked_out_at?->getTimestamp(),
            $record->counts_early_start,
            $record->breaks->map(fn (AttendanceBreak $break) => [$break->started_at->getTimestamp(), $break->ended_at?->getTimestamp()]),
        ]));
    }

    /**
     * Everything on the record's own page.
     *
     * @return array<string, mixed>
     */
    public function details(AttendanceRecord $record): array
    {
        $record->load(self::RECORD_DETAILS);

        return [
            'record' => [
                ...$this->describe($record),
                'clocked_in_with' => $record->clocked_in_with?->label(),
                'clocked_out_with' => $record->clocked_out_with?->label(),
                'clocked_in_input' => $record->clocked_in_at->format('Y-m-d\TH:i'),
                'clocked_out_input' => $record->clocked_out_at?->format('Y-m-d\TH:i'),
                'break_inputs' => $record->breaks->map(fn (AttendanceBreak $break) => [
                    'start' => $break->started_at->format('Y-m-d\TH:i'),
                    'end' => $break->ended_at?->format('Y-m-d\TH:i') ?? '',
                ]),
            ],
            'requests' => $this->openRequests($record->location)->where('record.id', $record->id)->values(),
            'history' => $this->history($record),
            'approvalProblem' => $this->approvalProblem($record),
            'photos' => $record->photos->map(fn (AttendancePhoto $photo) => [
                'id' => $photo->id,
                'label' => $photo->action->label(),
                'time' => $photo->taken_at->format('H:i'),
            ]),
        ];
    }

    /**
     * Who changed what, newest first.
     *
     * @return list<array{action: string, by: string|null, at: string, reason: string|null, changes: list<array{label: string, old: string|null, new: string|null}>}>
     */
    public function history(AttendanceRecord $record): array
    {
        $logs = ChangeLog::query()->whereMorphedTo('subject', $record)->with('user')->latest('id')->get();

        return array_values($logs->map(fn (ChangeLog $log) => [
            'action' => match ($log->action) {
                'record added' => 'Added',
                'record corrected' => 'Corrected',
                'time accepted' => 'Time accepted',
                'clock-out rejected' => 'Clock-out rejected',
                'record rejected' => 'Rejected',
                'early start answered' => ($log->new_values['counts_early_start'] ?? false) ? 'Early start counted' : 'Early start not counted',
                'record approved' => 'Approved',
                'record approved automatically' => 'Approved automatically',
                'record reopened' => 'Reopened',
                'record moved' => 'Moved to another location',
                default => $log->action,
            },
            'by' => $log->user?->name,
            'at' => $log->created_at->format('D j M, g:ia'),
            'reason' => $log->reason,
            'changes' => $this->describeChanges($log),
        ])->all());
    }

    /**
     * Every changed time in one line, for the export.
     */
    public function describeCorrections(AttendanceRecord $record): string
    {
        $lines = [];

        foreach (array_reverse($this->history($record)) as $entry) {
            foreach ($entry['changes'] as $change) {
                $lines[] = "{$change['label']}: ".($change['old'] ?? 'none').' → '.($change['new'] ?? 'none').($entry['reason'] ? " ({$entry['reason']})" : '');
            }
        }

        return implode('; ', $lines);
    }

    /**
     * One person's week for the staff app.
     *
     * @return array<string, mixed>
     */
    public function hours(Staff $staff, CarbonImmutable $monday): array
    {
        $records = AttendanceRecord::query()
            ->where('staff_id', $staff->id)
            ->whereDate('day', '>=', $monday)
            ->whereDate('day', '<=', $monday->addDays(6))
            ->with(self::RECORD_DETAILS)
            ->orderBy('clocked_in_at')
            ->get();

        $weeks = $this->overtimeWeeks($staff, $monday);
        $countedMinutes = fn (Collection $records) => (int) $records->sum(fn (AttendanceRecord $record) => $this->payService->countedMinutes($record));

        return [
            'overtime' => $this->describeOvertime($weeks),
            'counted_minutes' => $countedMinutes($records),
            // Each one is paid separately.
            'locations' => $records->groupBy('location_id')->map(fn (Collection $records, int $locationId) => [
                'id' => $locationId,
                'name' => $records->firstOrFail()->location->name,
                'counted_minutes' => $countedMinutes($records),
                'overtime' => $this->describeOvertime($weeks->only([$locationId])),
            ])->sortBy('name')->values(),
            'records' => $records->map(fn (AttendanceRecord $record) => [
                ...array_intersect_key($this->describe($record), array_flip([
                    'id', 'day', 'location', 'planned', 'clocked_in', 'clocked_out', 'ends_next_day', 'break_minutes', 'breaks', 'counted_minutes', 'early_minutes', 'status',
                ])),
                'early_start' => match (true) {
                    $record->earlyMinutes() === 0 => null,
                    $record->counts_early_start === null => 'Waiting',
                    default => $record->counts_early_start ? 'Approved' : 'Not approved',
                },
                'corrections' => array_values(array_filter($this->history($record), fn (array $entry) => $entry['changes'] !== [])),
            ]),
        ];
    }

    /**
     * Only the changes a person can read: times, breaks and the location.
     *
     * @return list<array{label: string, old: string|null, new: string|null}>
     */
    private function describeChanges(ChangeLog $log): array
    {
        $time = fn (?string $utc) => $utc ? CarbonImmutable::parse($utc, 'UTC')->setTimezone(config('app.timezone')) : null;
        $changes = [];

        foreach (['clocked_in_at' => 'Clock-in', 'clocked_out_at' => 'Clock-out'] as $field => $label) {
            if (array_key_exists($field, $log->new_values ?? [])) {
                $changes[] = [
                    'label' => $label,
                    'old' => $time($log->old_values[$field] ?? null)?->format('D j M, g:ia'),
                    'new' => $time($log->new_values[$field])?->format('D j M, g:ia'),
                ];
            }
        }

        if (isset($log->new_values['location'])) {
            $changes[] = ['label' => 'Location', 'old' => $log->old_values['location'] ?? null, 'new' => $log->new_values['location']];
        }

        if (isset($log->new_values['breaks'])) {
            $describe = fn (array $breaks) => implode(', ', array_map(
                fn (array $break) => "{$time($break[0])?->format('g:ia')} to ".($time($break[1])?->format('g:ia') ?? '?'),
                $breaks,
            )) ?: null;
            $changes[] = ['label' => 'Breaks', 'old' => $describe($log->old_values['breaks'] ?? []), 'new' => $describe($log->new_values['breaks'])];
        }

        return $changes;
    }

    /**
     * The overtime someone worked at each location that week, by location id. Locations without any are left out.
     *
     * @return Collection<int, array{minutes: int, approved_minutes: int|null}>
     */
    private function overtimeWeeks(Staff $staff, CarbonImmutable $monday): Collection
    {
        return Location::query()
            ->whereKey($staff->payHistory->pluck('location_id')->unique())
            ->get()
            ->toBase()
            ->keyBy('id')
            ->map(fn (Location $location) => $this->payService->weekOvertime($location, $staff, $monday))
            // When the pay type changed that week, the overtime is whatever is entered.
            ->map(fn (?array $week) => ['minutes' => $week['worked_minutes'] ?? $week['approved_minutes'] ?? 0, 'approved_minutes' => $week['approved_minutes'] ?? null])
            ->where('minutes', '>', 0);
    }

    /**
     * For staff: how much overtime they worked and what was decided, added together.
     *
     * @param  Collection<int, array{minutes: int, approved_minutes: int|null}>  $weeks
     * @return array{minutes: int, status: string, approved_minutes: int|null}|null
     */
    private function describeOvertime(Collection $weeks): ?array
    {
        if ($weeks->isEmpty()) {
            return null;
        }

        $minutes = (int) $weeks->sum('minutes');
        $approved = $weeks->contains('approved_minutes', null) ? null : (int) $weeks->sum('approved_minutes');

        return [
            'minutes' => $minutes,
            'approved_minutes' => $approved,
            'status' => match (true) {
                $approved === null => 'Waiting',
                $approved === 0 => 'Not approved',
                $approved < $minutes => 'Partly approved',
                default => 'Approved',
            },
        ];
    }

    /**
     * After this, a missing clock-out is flagged.
     */
    private function clockOutLimit(AttendanceRecord $record): CarbonImmutable
    {
        return $record->shift
            ? $record->shift->ends_at->addMinutes($record->location->missed_clock_out_minutes)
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
            'staff_id' => $record->staff_id,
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
            'counted_minutes' => $this->payService->countedMinutes($record),
            'early_minutes' => $record->earlyMinutes(),
            'counts_early_start' => $record->counts_early_start,
            'can_approve' => $this->canApproveFromList($record),
            'version' => $this->version($record),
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
            'staff_id' => $shift->staff_id,
            'staff' => $shift->staff->name,
            'location' => $shift->location->name,
            'planned' => $this->describePlanned($shift),
            'clocked_in' => null,
            'clocked_out' => null,
            'ends_next_day' => false,
            'is_on_break' => false,
            'break_minutes' => 0,
            'breaks' => [],
            'counted_minutes' => null,
            'early_minutes' => 0,
            'counts_early_start' => null,
            'can_approve' => false,
            'version' => null,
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
