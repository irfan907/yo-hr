<?php

namespace App\Modules\Attendance;

use App\Enums\ClockMethod;
use App\Enums\RecordStatus;
use App\Enums\RequestStatus;
use App\Models\AttendanceBreak;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Pay\PayService;
use App\Notifications\StaffAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The owner's changes to records. Every change is saved in the change log.
 */
class RecordService
{
    public function __construct(private AttendanceService $attendanceService, private PayService $payService) {}

    /**
     * The owner's correction of a whole record, breaks included.
     *
     * @param  array{clocked_in: string, clocked_out: string|null, breaks: list<array{start: string, end: string}>, reason: string}  $times  local times
     * @param  string|null  $version  AttendanceService::version() of what the owner saw
     */
    public function correct(AttendanceRecord $record, array $times, ?string $version = null): void
    {
        DB::transaction(function () use ($record, $times, $version) {
            $this->refreshIfSeen($record, $version);
            $this->setTimes(
                $record,
                $this->keepIfSameMinute($times['clocked_in'], $record->clocked_in_at),
                $times['clocked_out'] ? $this->keepIfSameMinute($times['clocked_out'], $record->clocked_out_at) : null,
            );
            [$oldBreaks, $newBreaks] = $this->replaceBreaks($record, $times['breaks']);

            if (! $record->isDirty() && $oldBreaks === $newBreaks) {
                throw ValidationException::withMessages(['clocked_in' => 'Nothing has changed.']);
            }

            $this->saveWithLog($record, 'record corrected', $times['reason'], $oldBreaks === $newBreaks ? null : [$oldBreaks, $newBreaks]);
            $this->notifyCorrected($record);
        });
    }

    /**
     * Change a clock-in or clock-out. The old times stay in the change log.
     */
    public function correctTimes(AttendanceRecord $record, CarbonImmutable $clockedIn, ?CarbonImmutable $clockedOut, string $reason): void
    {
        $this->setTimes($record, $clockedIn, $clockedOut);
        $this->saveWithLog($record, 'record corrected', $reason);
    }

    /**
     * Add a record nobody clocked.
     *
     * @param  array{staff_id: int, location_id: int, shift_id: int|null}  $who
     * @param  array{clocked_in: string, clocked_out: string|null, breaks: list<array{start: string, end: string}>, reason: string}  $times  local times
     */
    public function add(array $who, array $times): AttendanceRecord
    {
        $shift = $who['shift_id'] ? Shift::query()->whereKey($who['shift_id'])->firstOrFail() : null;

        if ($shift?->attendanceRecord()->exists()) {
            throw ValidationException::withMessages(['clocked_in' => 'This shift already has a record.']);
        }

        if (! $shift && Staff::query()->whereKey($who['staff_id'])->whereRelation('locations', 'locations.id', $who['location_id'])->doesntExist()) {
            throw ValidationException::withMessages(['staff_id' => 'This person is not assigned to this location.']);
        }

        return DB::transaction(function () use ($who, $times, $shift) {
            $clockedIn = CarbonImmutable::parse($times['clocked_in']);
            $record = new AttendanceRecord([...$who, 'day' => $shift->day ?? $clockedIn->startOfDay()]);
            $this->setTimes($record, $clockedIn, $times['clocked_out'] ? CarbonImmutable::parse($times['clocked_out']) : null);
            $record->save();
            [, $breaks] = $this->replaceBreaks($record, $times['breaks']);
            ChangeLog::record($record, 'record added', null, [
                ...array_intersect_key($record->getAttributes(), array_flip(['clocked_in_at', 'clocked_out_at'])),
                'breaks' => $breaks,
            ], $times['reason']);
            $this->payService->clearOvertimeApproval($record);
            $this->notifyCorrected($record);

            return $record;
        });
    }

    /**
     * The record was made at the wrong location. Its shift is at the old one, so it is left behind.
     */
    public function move(AttendanceRecord $record, int $locationId, string $reason): void
    {
        $this->refuseIfLocked($record);
        $from = $record->location;
        $to = $record->staff->locations->where('is_active', true)->firstWhere('id', $locationId);

        if (! $to || $to->is($from)) {
            throw ValidationException::withMessages(['location_id' => "Choose another location {$record->staff->name} works at."]);
        }

        if ($problem = $this->payService->finalisedProblem($to, $record->day)) {
            throw ValidationException::withMessages(['location_id' => "{$to->name}: {$problem}"]);
        }

        DB::transaction(function () use ($record, $from, $to, $reason) {
            // The hours leave one location's week and join the other's.
            $this->payService->clearOvertimeApproval($record);
            // Without a shift there is no planned start to be early for.
            $record->update(['location_id' => $to->id, 'shift_id' => null, 'counts_early_start' => null]);
            $record->setRelation('location', $to)->unsetRelation('shift');
            StaffRequest::query()->where('attendance_record_id', $record->id)->where('status', RequestStatus::Waiting)->update(['location_id' => $to->id]);
            ChangeLog::record($record, 'record moved', ['location' => $from->name], ['location' => $to->name], $reason);
            $this->payService->clearOvertimeApproval($record);
            $this->notifyCorrected($record);
        });
    }

    /**
     * The owner says whether the time before the planned start counts.
     */
    public function answerEarlyStart(AttendanceRecord $record, bool $counts): void
    {
        DB::transaction(function () use ($record, $counts) {
            $record->refresh();
            $this->refuseIfLocked($record);
            $record->fill(['counts_early_start' => $counts]);

            if ($record->isDirty()) {
                $this->saveWithLog($record, 'early start answered', null);
            }
        });
    }

    /**
     * Does nothing if it is already approved, so a double-click is safe.
     *
     * @param  string|null  $version  AttendanceService::version() of what the owner saw
     */
    public function approve(AttendanceRecord $record, ?string $version = null): void
    {
        DB::transaction(function () use ($record, $version) {
            $this->refreshIfSeen($record, $version);

            if ($record->approved_at) {
                return;
            }

            $problem = $this->attendanceService->approvalProblem($record)
                ?? $this->payService->finalisedProblem($record->location, $record->day)
                ?? ($this->isOverlapping($record) ? 'These times overlap another record for this person. Correct one of them first.' : null);

            if ($problem) {
                throw ValidationException::withMessages(['approve' => $problem]);
            }

            $record->fill(['approved_at' => now()]);
            $this->saveWithLog($record, 'record approved', null);
        });
    }

    /**
     * Whether someone's hours would be counted twice. A late clock-out can cause it.
     */
    public function isOverlapping(AttendanceRecord $record): bool
    {
        return $this->overlapsAnother($record, $record->clocked_in_at, $record->clocked_out_at);
    }

    /**
     * For someone who has just clocked out, if the owner turned automatic approval on.
     * An allowed early clock-in is approved too, without counting the early minutes, as before any answer.
     * Anything else with a flag, a waiting request or no planned shift still waits for the owner.
     * So do a manager's own hours, unless the owner allowed it for them.
     */
    public function approveIfNothingToCheck(AttendanceRecord $record): void
    {
        if ($this->isManagerWhoWaits($record->staff)) {
            return;
        }

        $hasRequest = StaffRequest::query()->where('attendance_record_id', $record->id)->where('status', RequestStatus::Waiting)->exists();
        $earlyMinutes = $record->earlyMinutes();

        // More than the limit is possible when the shift was moved after they clocked in.
        if ($earlyMinutes > 0 && $earlyMinutes <= $record->location->earliest_clock_in_minutes) {
            $record->counts_early_start ??= false;
        }

        if (! $hasRequest && $this->attendanceService->canApproveFromList($record) && ! $this->isOverlapping($record)) {
            $record->fill(['approved_at' => now()]);
            $this->saveWithLog($record, 'record approved automatically', null);
        } else {
            $record->discardChanges();
        }
    }

    /**
     * Someone whose access ended has no locations, so they are like any other staff.
     */
    private function isManagerWhoWaits(Staff $staff): bool
    {
        return User::query()
            ->where('is_owner', false)
            ->where('auto_approves_own_hours', false)
            ->whereHas('locations')
            // The same two ways as User::ownStaffId().
            ->where(fn (Builder $query) => $query
                ->where('staff_id', $staff->id)
                ->orWhere(fn (Builder $query) => $query->whereNull('staff_id')->where('email', $staff->email)))
            ->exists();
    }

    public function reopen(AttendanceRecord $record, string $reason): void
    {
        if (! $record->approved_at) {
            throw ValidationException::withMessages(['reason' => 'This record isn’t approved.']);
        }

        if ($problem = $this->payService->finalisedProblem($record->location, $record->day)) {
            throw ValidationException::withMessages(['reason' => $problem]);
        }

        $old = ['approved_at' => $record->getRawOriginal('approved_at')];
        $record->update(['approved_at' => null]);
        ChangeLog::record($record, 'record reopened', $old, ['approved_at' => null], $reason);
        $this->payService->clearOvertimeApproval($record);
    }

    /**
     * Accept a time sent after a failed location check, exactly as it was recorded.
     */
    public function confirmTime(AttendanceRecord $record, bool $isClockIn): void
    {
        $this->refuseIfLocked($record);
        $record->fill([$isClockIn ? 'is_clock_in_provisional' : 'is_clock_out_provisional' => false]);
        $this->saveWithLog($record, 'time accepted', null);
    }

    /**
     * The clock-out didn't happen as sent, so the owner has to add the real one.
     */
    public function rejectClockOut(AttendanceRecord $record, ?string $reason): void
    {
        $this->refuseIfLocked($record);
        $record->fill(['clocked_out_at' => null, 'clocked_out_with' => null, 'is_clock_out_provisional' => false]);
        $this->saveWithLog($record, 'clock-out rejected', $reason);
    }

    /**
     * The person wasn't at work. The record is kept but never counts, and the shift is free again.
     */
    public function rejectRecord(AttendanceRecord $record, ?string $reason): void
    {
        $this->refuseIfLocked($record);
        $record->breaks()->update(['is_open' => null]);
        $record->fill(['rejected_at' => now(), 'is_open' => null, 'shift_id' => null]);
        $this->saveWithLog($record, 'record rejected', $reason);
    }

    /**
     * Only for the owner's own changes. A request's answer has its own notification.
     */
    private function notifyCorrected(AttendanceRecord $record): void
    {
        $record->staff->notify(new StaffAlert('Your hours were changed', "See what changed on {$record->day->format('D j M')} in My hours.", 'hours'));
    }

    /**
     * Checks the times and puts them on the record without saving.
     */
    private function setTimes(AttendanceRecord $record, CarbonImmutable $clockedIn, ?CarbonImmutable $clockedOut): void
    {
        $this->refuseIfLocked($record);

        $problem = match (true) {
            $clockedIn->isFuture() || $clockedOut?->isFuture() => 'The time can’t be in the future.',
            $clockedOut?->lte($clockedIn) => 'The clock-out must be after the clock-in.',
            $clockedOut === null && $record->clocked_out_at !== null => 'Enter the clock-out.',
            $this->overlapsAnother($record, $clockedIn, $clockedOut) => 'These times overlap another record for this person.',
            default => null,
        };

        if ($problem) {
            // "time" is the field when a request is answered.
            throw ValidationException::withMessages(['clocked_in' => $problem, 'time' => $problem]);
        }

        $record->fill(['clocked_in_at' => $clockedIn, 'clocked_out_at' => $clockedOut]);

        // The owner has now set these times, so nothing about them is waiting any more.
        if ($record->isDirty('clocked_in_at')) {
            $record->fill(['clocked_in_with' => ClockMethod::Owner, 'is_clock_in_provisional' => false, 'counts_early_start' => null]);
        }

        if ($record->isDirty('clocked_out_at')) {
            $record->fill(['clocked_out_with' => ClockMethod::Owner, 'is_clock_out_provisional' => false, 'is_open' => null]);
            // A break left running keeps its missing end, for the owner to add.
            $record->breaks()->update(['is_open' => null]);
        }
    }

    private function overlapsAnother(AttendanceRecord $record, CarbonImmutable $clockedIn, ?CarbonImmutable $clockedOut): bool
    {
        // Someone still working is there until now. After a forgotten clock-out, only the clock-in is known.
        $isWorking = fn (AttendanceRecord $record) => $this->attendanceService->status($record) === RecordStatus::Open;
        $end = $clockedOut ?? ($isWorking($record) ? now() : $clockedIn->addMinute());

        return AttendanceRecord::query()
            ->where('staff_id', $record->staff_id)
            ->when($record->exists, fn (Builder $query) => $query->whereKeyNot($record->id))
            ->whereNull('rejected_at')
            ->where('clocked_in_at', '<', $end->utc())
            ->where(fn (Builder $query) => $query->whereNull('clocked_out_at')->orWhere('clocked_out_at', '>', $clockedIn->utc()))
            ->get()
            ->contains(fn (AttendanceRecord $other) => $other->clocked_out_at !== null || $other->clocked_in_at->gte($clockedIn) || $isWorking($other));
    }

    /**
     * The form shows whole minutes, so keep the recorded seconds when a time wasn't changed.
     * This also keeps the right one of the two 1:30ams when the clocks go back.
     */
    private function keepIfSameMinute(string $localTime, ?CarbonImmutable $recorded): CarbonImmutable
    {
        return $recorded?->format('Y-m-d\TH:i') === $localTime ? $recorded : CarbonImmutable::parse($localTime);
    }

    /**
     * @param  list<array{start: string, end: string}>  $breaks  local times
     * @return array{list<array{string, string|null}>, list<array{string, string|null}>} the old and new breaks in UTC
     */
    private function replaceBreaks(AttendanceRecord $record, array $breaks): array
    {
        $describe = fn (AttendanceBreak $break) => [$break->started_at->utc()->toDateTimeString(), $break->ended_at?->utc()->toDateTimeString()];
        $current = $record->breaks()->get();
        $old = array_values($current->map($describe)->all());
        $previousEnd = $record->clocked_in_at->startOfMinute();
        $limit = $record->clocked_out_at ?? now();
        usort($breaks, fn (array $a, array $b) => $a['start'] <=> $b['start']);
        $new = [];

        foreach ($breaks as $position => $break) {
            $before = $current->get($position);
            $start = $this->keepIfSameMinute($break['start'], $before?->started_at);
            $end = $this->keepIfSameMinute($break['end'], $before?->ended_at);

            if ($end->lte($start) || $start->startOfMinute()->lt($previousEnd) || $end->startOfMinute()->gt($limit)) {
                throw ValidationException::withMessages(['breaks' => 'Each break must be inside the clock-in and clock-out, and breaks can’t overlap.']);
            }

            $previousEnd = $end->startOfMinute();
            $new[] = new AttendanceBreak(['started_at' => $start, 'ended_at' => $end]);
        }

        $newDescriptions = array_map($describe, $new);

        if ($newDescriptions !== $old) {
            $record->breaks()->delete();
            $record->breaks()->saveMany($new);
            $record->unsetRelation('breaks');
        }

        return [$old, $newDescriptions];
    }

    /**
     * Read the record again, and stop if its times aren't the ones on the page.
     */
    private function refreshIfSeen(AttendanceRecord $record, ?string $version): void
    {
        $record->refresh();

        if ($version !== null && $version !== $this->attendanceService->version($record)) {
            throw ValidationException::withMessages(['version' => 'This record changed since you opened it. Check the times below, then try again.']);
        }
    }

    private function refuseIfLocked(AttendanceRecord $record): void
    {
        $problem = match (true) {
            $record->rejected_at !== null => 'This record was rejected. Add a new one instead.',
            $record->approved_at !== null => 'This record is approved. Reopen it first.',
            default => $this->payService->finalisedProblem($record->location, $record->day),
        };

        if ($problem) {
            throw ValidationException::withMessages(['clocked_in' => $problem, 'time' => $problem, 'request' => $problem]);
        }
    }

    /**
     * @param  array{list<mixed>, list<mixed>}|null  $breaks  the old and new breaks, if they changed
     */
    private function saveWithLog(AttendanceRecord $record, string $action, ?string $reason, ?array $breaks = null): void
    {
        $changed = array_flip(array_keys($record->getDirty()));
        $old = array_intersect_key($record->getRawOriginal(), $changed);
        $record->save();
        $new = array_intersect_key($record->getAttributes(), $changed);

        if ($breaks) {
            [$old['breaks'], $new['breaks']] = $breaks;
        }

        // Times in the log are in UTC, as in the database.
        ChangeLog::record($record, $action, $old, $new, $reason);
    }
}
