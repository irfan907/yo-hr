<?php

namespace App\Modules\Attendance;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Pay\PayService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One attendance record: correcting, approving and reopening it, or adding a missing one.
 */
class RecordsController extends Controller
{
    public function __construct(private AttendanceService $attendanceService, private RecordService $recordService) {}

    public function show(Location $location, AttendanceRecord $record, PayService $payService): Response
    {
        return Inertia::render('attendance/record', [
            ...$this->attendanceService->details($record),
            // Why it is locked, or null.
            'finalisedProblem' => $payService->finalisedProblem($location, $record->day),
            // Where it can be moved, if it was recorded at the wrong one.
            'otherLocations' => $record->staff->locations->where('is_active', true)->whereNotIn('id', [$location->id])->filter(User::current()->canOpen(...))->values()->map->only(['id', 'name']),
        ]);
    }

    public function create(Request $request, Location $location): Response
    {
        $shiftId = $request->validate(['shift' => ['nullable', 'integer']])['shift'] ?? null;
        $shift = $shiftId ? $location->shifts()->whereKey($shiftId)->whereDoesntHave('attendanceRecord')->firstOrFail() : null;

        return Inertia::render('attendance/create', [
            'shift' => $shift ? [
                'id' => $shift->id,
                'staff_id' => $shift->staff_id,
                'clocked_in' => $shift->starts_at->format('Y-m-d\TH:i'),
                'clocked_out' => $shift->ends_at->format('Y-m-d\TH:i'),
            ] : null,
            'staff' => Staff::query()->knownAt($location)->whereKeyNot(User::current()->ownStaffId() ?? 0)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, Location $location): RedirectResponse
    {
        $who = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists(Staff::class, 'id')],
            'shift_id' => ['nullable', 'integer', Rule::exists(Shift::class, 'id')->where('staff_id', $request->integer('staff_id'))->where('location_id', $location->id)],
        ], attributes: ['staff_id' => 'person']);
        Gate::authorize('manage-work-of', Staff::query()->whereKey($who['staff_id'])->firstOrFail());
        $times = $this->validateTimes($request, needsClockOut: true);

        $record = $this->recordService->add([
            'staff_id' => (int) $who['staff_id'],
            'location_id' => $location->id,
            'shift_id' => isset($who['shift_id']) ? (int) $who['shift_id'] : null,
        ], $times);

        return $this->backToRecord($record, 'Record added.');
    }

    public function update(Request $request, Location $location, AttendanceRecord $record): RedirectResponse
    {
        Gate::authorize('manage-work-of', $record->staff);
        $this->recordService->correct($record, $this->validateTimes($request, needsClockOut: false), $this->validateVersion($request));

        return $this->backToRecord($record, 'Record corrected.');
    }

    public function approve(Request $request, Location $location, AttendanceRecord $record): RedirectResponse
    {
        Gate::authorize('manage-work-of', $record->staff);
        $this->recordService->approve($record, $this->validateVersion($request));

        return $this->backToRecord($record, 'Record approved.');
    }

    public function reopen(Request $request, Location $location, AttendanceRecord $record): RedirectResponse
    {
        Gate::authorize('manage-work-of', $record->staff);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $this->recordService->reopen($record, $reason);

        return $this->backToRecord($record, 'Record reopened.');
    }

    /**
     * For a record at the wrong location. It opens at the new one.
     */
    public function move(Request $request, Location $location, AttendanceRecord $record): RedirectResponse
    {
        $validated = $request->validate([
            'location_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => 'Give a reason. It stays with the record.', 'location_id.required' => 'Choose a location.']);
        Gate::authorize('manage-work-of', $record->staff);
        Gate::authorize('open-location', Location::query()->whereKey($validated['location_id'])->firstOrFail());
        $this->recordService->move($record, (int) $validated['location_id'], $validated['reason']);

        return $this->backToRecord($record, "Record moved to {$record->location->name}.");
    }

    /**
     * Approve several from the list. Any with something to look at, or changed since the list was opened, are left for the owner to open.
     */
    public function approveMany(Request $request, Location $location): RedirectResponse
    {
        $versions = $request->validate(['versions' => ['array'], 'versions.*' => ['string']])['versions'] ?? [];
        $records = $this->validateRecords($request, $location);
        $approved = $records
            ->filter(fn (AttendanceRecord $record) => ($versions[$record->id] ?? null) === null || $versions[$record->id] === $this->attendanceService->version($record))
            ->filter(fn (AttendanceRecord $record) => $this->attendanceService->canApproveFromList($record) && ! $this->recordService->isOverlapping($record))
            ->each(fn (AttendanceRecord $record) => $this->recordService->approve($record))
            ->count();
        $left = $records->count() - $approved;

        return $this->backToList("{$approved} approved.".($left ? " {$left} must be opened first." : ''));
    }

    public function answerEarlyStarts(Request $request, Location $location): RedirectResponse
    {
        $counts = $request->validate(['counts' => ['required', 'boolean']])['counts'];
        $answered = $this->validateRecords($request, $location)
            ->filter(fn (AttendanceRecord $record) => $record->earlyMinutes() > 0 && ! $record->approved_at && ! $record->rejected_at)
            ->each(fn (AttendanceRecord $record) => $this->recordService->answerEarlyStart($record, (bool) $counts))
            ->count();

        return $this->backToList("{$answered} early ".($answered === 1 ? 'start' : 'starts').($counts ? ' counted.' : ' not counted.'));
    }

    /**
     * The ones chosen in the list, leaving out a manager's own.
     *
     * @return Collection<int, AttendanceRecord>
     */
    private function validateRecords(Request $request, Location $location): Collection
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];

        return $location->records()->whereKey($ids)->whereNot('staff_id', User::current()->ownStaffId() ?? 0)->with(['shift', 'breaks', 'location'])->get();
    }

    /**
     * Which times the page showed.
     */
    private function validateVersion(Request $request): ?string
    {
        return $request->validate(['version' => ['nullable', 'string']])['version'] ?? null;
    }

    /**
     * @return array{clocked_in: string, clocked_out: string|null, breaks: list<array{start: string, end: string}>, reason: string}
     */
    private function validateTimes(Request $request, bool $needsClockOut): array
    {
        $time = 'date_format:Y-m-d\TH:i';
        $validated = $request->validate([
            'clocked_in' => ['required', $time],
            'clocked_out' => [$needsClockOut ? 'required' : 'nullable', $time],
            'breaks' => ['array', 'max:20'],
            'breaks.*.start' => ['required', $time],
            'breaks.*.end' => ['required', $time],
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => 'Give a reason. It stays with the record.'], [
            'clocked_in' => 'clock-in', 'clocked_out' => 'clock-out', 'breaks.*.start' => 'break start', 'breaks.*.end' => 'break end',
        ]);

        return [
            'clocked_in' => $validated['clocked_in'],
            'clocked_out' => $validated['clocked_out'] ?? null,
            'breaks' => array_values(array_map(fn (array $break) => ['start' => $break['start'], 'end' => $break['end']], $validated['breaks'] ?? [])),
            'reason' => $validated['reason'],
        ];
    }

    private function backToRecord(AttendanceRecord $record, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('records.show', ['location' => $record->location_id, 'record' => $record]);
    }

    private function backToList(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
