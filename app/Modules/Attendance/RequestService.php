<?php

namespace App\Modules\Attendance;

use App\Enums\ClockMethod;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Modules\Pay\PayService;
use App\Notifications\StaffAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff ask for a record to be fixed, and the owner answers.
 */
class RequestService
{
    public function __construct(private ClockService $clockService, private RecordService $recordService, private PayService $payService) {}

    /**
     * @param  array{type: RequestType, day: string, time: string|null, message: string|null}  $details
     */
    public function send(Staff $staff, array $details): StaffRequest
    {
        $day = CarbonImmutable::parse($details['day']);
        $record = $this->findRecord($staff, $details['type'], $day, null);

        return StaffRequest::query()->create([
            ...$details,
            'staff_id' => $staff->id,
            'attendance_record_id' => $record?->id,
            'location_id' => $record->location_id ?? $this->findLocationId($staff, $details['type'], $day),
        ]);
    }

    /**
     * The location check failed, so clock in or out at a time the owner must accept.
     *
     * @param  array{latitude: float, longitude: float, accuracy: float}|null  $position
     */
    public function clockProvisionally(Staff $staff, bool $isClockIn, ?array $position, bool $withoutShift, ?int $locationId, ?string $message): void
    {
        DB::transaction(function () use ($staff, $isClockIn, $position, $withoutShift, $locationId, $message) {
            $record = $isClockIn
                ? $this->clockService->clockInProvisionally($staff, $position, $withoutShift, $locationId)
                : $this->clockService->clockOutProvisionally($staff, $position);

            // Nothing was recorded if this is the second half of a double tap.
            if ($record) {
                StaffRequest::query()->create([
                    'staff_id' => $staff->id,
                    'location_id' => $record->location_id,
                    'attendance_record_id' => $record->id,
                    'type' => $isClockIn ? RequestType::LocationClockIn : RequestType::LocationClockOut,
                    'day' => $record->day,
                    'time' => now()->format('H:i'),
                    'message' => $message,
                ]);
            }
        });
    }

    /**
     * Accept the time, or a different one if the owner changed it.
     */
    public function accept(StaffRequest $request, Location $location, ?string $time, ?string $note): void
    {
        $this->refuseIfAnswered($request);

        DB::transaction(function () use ($request, $location, $time, $note) {
            $request->location_id = $location->id;
            $isChanged = $time !== $request->time;

            if ($request->type->setsTime()) {
                $this->applyTime($request, $time ?? throw ValidationException::withMessages(['time' => 'Enter the correct time.']), $isChanged, $note);
            }

            $this->answer($request, $isChanged ? RequestStatus::Changed : RequestStatus::Accepted, $note);
        });
    }

    public function reject(StaffRequest $request, Location $location, ?string $note): void
    {
        $this->refuseIfAnswered($request);

        DB::transaction(function () use ($request, $location, $note) {
            $request->location_id = $location->id;
            $record = $request->attendanceRecord;

            if ($record && $request->type === RequestType::LocationClockIn) {
                $this->recordService->rejectRecord($record, $note);
                StaffRequest::query()
                    ->where('attendance_record_id', $record->id)
                    ->where('status', RequestStatus::Waiting)
                    ->whereKeyNot($request->id)
                    ->get()
                    ->each(fn (StaffRequest $other) => $this->answer($other, RequestStatus::Rejected, $note));
            } elseif ($record && $request->type === RequestType::LocationClockOut) {
                $this->recordService->rejectClockOut($record, $note);
            }

            $this->answer($request, RequestStatus::Rejected, $note);
        });
    }

    private function applyTime(StaffRequest $request, string $time, bool $isChanged, ?string $note): void
    {
        $record = $request->attendanceRecord ?? $this->findRecord($request->staff, $request->type, $request->day, $request->location_id);
        $reason = $note ?? $request->type->label();

        if ($request->type->isLocationCheck() && ! $isChanged && $record) {
            $this->recordService->confirmTime($record, $request->type->isClockIn());

            return;
        }

        if ($request->type->isClockIn()) {
            $record
                ? $this->recordService->correctTimes($record, $this->timeNear($record->day, $time, $record->shift->starts_at ?? $record->clocked_in_at), $record->clocked_out_at, $reason)
                : $record = $this->addRecord($request, $time, $reason);
        } else {
            $record ??= throw ValidationException::withMessages(['time' => 'There is no clock-in that day. Add the clock-in first.']);
            $clockedOut = CarbonImmutable::parse("{$record->clocked_in_at->toDateString()} {$time}");
            $this->recordService->correctTimes($record, $record->clocked_in_at, $clockedOut->lte($record->clocked_in_at) ? $clockedOut->addDay() : $clockedOut, $reason);
        }

        $request->attendance_record_id = $record->id;
    }

    /**
     * For someone who never clocked in. Without a clock-out it stays incomplete.
     */
    private function addRecord(StaffRequest $request, string $time, string $reason): AttendanceRecord
    {
        $shift = $this->shiftsWithoutRecord($request->staff, $request->day, $request->location_id)->first()
            ?? throw ValidationException::withMessages(['time' => "{$request->staff->name} has no shift or record that day. Add the shift to the rota first."]);

        if ($problem = $this->payService->finalisedProblem($shift->location, $shift->day)) {
            throw ValidationException::withMessages(['time' => $problem]);
        }

        $record = AttendanceRecord::query()->create([
            'staff_id' => $shift->staff_id,
            'location_id' => $shift->location_id,
            'shift_id' => $shift->id,
            'day' => $shift->day,
            // While the shift is running they can still clock out themselves.
            'is_open' => $shift->ends_at->isFuture() && ! $this->clockService->isClockedIn($shift->staff) ? true : null,
            'clocked_in_at' => $this->timeNear($shift->day, $time, $shift->starts_at),
            'clocked_in_with' => ClockMethod::Owner,
        ]);
        ChangeLog::record($record, 'record added', null, ['clocked_in_at' => $record->getAttributes()['clocked_in_at']], $reason);
        $this->payService->clearOvertimeApproval($record);

        return $record;
    }

    /**
     * The record a request is most likely about.
     *
     * @param  int|null  $locationId  null before anyone has answered, when it could be at any of theirs
     */
    private function findRecord(Staff $staff, RequestType $type, CarbonImmutable $day, ?int $locationId): ?AttendanceRecord
    {
        // A shift with no record means that shift is the one they forgot.
        if ($type === RequestType::ForgotClockIn && $this->shiftsWithoutRecord($staff, $day, $locationId)->isNotEmpty()) {
            return null;
        }

        $records = AttendanceRecord::query()
            ->where('staff_id', $staff->id)
            ->whereDate('day', $day)
            ->whereNull('rejected_at')
            ->when($locationId, fn (Builder $query) => $query->where('location_id', $locationId))
            ->orderBy('clocked_in_at')
            ->get();
        $unfinished = $records->last(fn (AttendanceRecord $record) => $record->clocked_out_at === null);

        if ($type === RequestType::ForgotClockOut && $unfinished) {
            return $unfinished;
        }

        // Worked at two locations that day, so don't guess which one this is about.
        if ($records->unique('location_id')->count() > 1) {
            return null;
        }

        return $type === RequestType::ForgotClockOut ? $records->last() : $records->first();
    }

    /**
     * Where a request without a record belongs, or null if it could be several places.
     */
    private function findLocationId(Staff $staff, RequestType $type, CarbonImmutable $day): ?int
    {
        $shifts = $type === RequestType::ForgotClockIn
            ? $this->shiftsWithoutRecord($staff, $day, null)
            : Shift::query()->where('staff_id', $staff->id)->whereNotNull('published_at')->whereDate('day', $day)->get();
        $places = $shifts->isEmpty() ? $staff->locations->where('is_active', true)->pluck('id') : $shifts->pluck('location_id')->unique();

        return $places->count() === 1 ? $places->first() : null;
    }

    /**
     * @return Collection<int, Shift>
     */
    private function shiftsWithoutRecord(Staff $staff, CarbonImmutable $day, ?int $locationId): Collection
    {
        return Shift::query()
            ->where('staff_id', $staff->id)
            ->whereNotNull('published_at')
            ->whereDate('day', $day)
            ->where('starts_at', '<=', now()->utc())
            ->whereDoesntHave('attendanceRecord')
            ->when($locationId, fn (Builder $query) => $query->where('location_id', $locationId))
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * On a night shift, "00:30" means after midnight, so use the date closest to the planned time.
     */
    private function timeNear(CarbonImmutable $day, string $time, CarbonImmutable $planned): CarbonImmutable
    {
        $sameDay = CarbonImmutable::parse("{$day->toDateString()} {$time}");
        $nextDay = CarbonImmutable::parse("{$day->addDay()->toDateString()} {$time}");

        return $sameDay->diffInMinutes($planned, true) <= $nextDay->diffInMinutes($planned, true) ? $sameDay : $nextDay;
    }

    private function answer(StaffRequest $request, RequestStatus $status, ?string $note): void
    {
        $request->fill(['status' => $status, 'owner_note' => $note, 'answered_at' => now()])->save();
        ChangeLog::record($request, 'request answered', ['status' => RequestStatus::Waiting->value], ['status' => $status->value], $note);
        $request->staff->notify(new StaffAlert(
            'Your request was answered',
            "{$request->type->label()}, {$request->day->format('D j M')}: {$status->value}.",
            'requests',
        ));
    }

    private function refuseIfAnswered(StaffRequest $request): void
    {
        if ($request->status !== RequestStatus::Waiting) {
            throw ValidationException::withMessages(['request' => 'This request has already been answered.']);
        }
    }
}
