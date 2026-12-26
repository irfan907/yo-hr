<?php

namespace App\Modules\Attendance;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One attendance record: correcting, approving and reopening it, or adding a missing one.
 */
class RecordsController extends Controller
{
    public function __construct(private AttendanceService $attendanceService, private RecordService $recordService) {}

    public function show(AttendanceRecord $record): Response
    {
        return Inertia::render('attendance/record', $this->attendanceService->details($record));
    }

    public function create(Request $request): Response
    {
        $shiftId = $request->validate(['shift' => ['nullable', 'integer']])['shift'] ?? null;
        $shift = $shiftId ? Shift::query()->whereKey($shiftId)->whereDoesntHave('attendanceRecord')->firstOrFail() : null;

        return Inertia::render('attendance/create', [
            'shift' => $shift ? [
                'id' => $shift->id,
                'staff_id' => $shift->staff_id,
                'location_id' => $shift->location_id,
                'clocked_in' => $shift->starts_at->format('Y-m-d\TH:i'),
                'clocked_out' => $shift->ends_at->format('Y-m-d\TH:i'),
            ] : null,
            'staff' => Staff::query()->with('locations')->orderBy('name')->get()->map(fn (Staff $person) => [
                ...$person->only(['id', 'name']),
                'location_ids' => $person->locations->pluck('id'),
            ]),
            'locations' => Location::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $who = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists(Staff::class, 'id')],
            'location_id' => ['required', 'integer', Rule::exists(Location::class, 'id')],
            'shift_id' => ['nullable', 'integer', Rule::exists(Shift::class, 'id')->where('staff_id', $request->integer('staff_id'))],
        ], attributes: ['staff_id' => 'person', 'location_id' => 'location']);
        $times = $this->validateTimes($request, needsClockOut: true);

        $record = $this->recordService->add([
            'staff_id' => (int) $who['staff_id'],
            'location_id' => (int) $who['location_id'],
            'shift_id' => isset($who['shift_id']) ? (int) $who['shift_id'] : null,
        ], $times);

        return $this->backToRecord($record, 'Record added.');
    }

    public function update(Request $request, AttendanceRecord $record): RedirectResponse
    {
        $this->recordService->correct($record, $this->validateTimes($request, needsClockOut: false));

        return $this->backToRecord($record, 'Record corrected.');
    }

    public function approve(AttendanceRecord $record): RedirectResponse
    {
        $this->recordService->approve($record);

        return $this->backToRecord($record, 'Record approved.');
    }

    public function reopen(Request $request, AttendanceRecord $record): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $this->recordService->reopen($record, $reason);

        return $this->backToRecord($record, 'Record reopened.');
    }

    /**
     * Approve several from the list. Any with something to look at are left for the owner to open.
     */
    public function approveMany(Request $request): RedirectResponse
    {
        $records = $this->validateRecords($request);
        $approved = $records->filter(fn (AttendanceRecord $record) => $this->attendanceService->canApproveFromList($record))
            ->each(fn (AttendanceRecord $record) => $this->recordService->approve($record))
            ->count();
        $left = $records->count() - $approved;

        return $this->backToList("{$approved} approved.".($left ? " {$left} must be opened first." : ''));
    }

    public function answerEarlyStarts(Request $request): RedirectResponse
    {
        $counts = $request->validate(['counts' => ['required', 'boolean']])['counts'];
        $answered = $this->validateRecords($request)
            ->filter(fn (AttendanceRecord $record) => $record->earlyMinutes() > 0 && ! $record->approved_at && ! $record->rejected_at)
            ->each(fn (AttendanceRecord $record) => $this->recordService->answerEarlyStart($record, (bool) $counts))
            ->count();

        return $this->backToList("{$answered} early ".($answered === 1 ? 'start' : 'starts').($counts ? ' counted.' : ' not counted.'));
    }

    /**
     * @return Collection<int, AttendanceRecord>
     */
    private function validateRecords(Request $request): Collection
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];

        return AttendanceRecord::query()->whereKey($ids)->with(['shift', 'breaks'])->get();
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

        return to_route('records.show', $record);
    }

    private function backToList(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
