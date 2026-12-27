<?php

use App\Enums\ClockMethod;
use App\Enums\RequestType;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Attendance\RecordService;
use App\Modules\Pay\PayService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-30 12:00');
    $this->sam = makeStaff();
    $this->owner = User::factory()->create(['name' => 'Olive Owner']);
    $this->actingAs($this->owner);
});

function times(array $changes = []): array
{
    return ['clocked_in' => '2026-12-29T09:00', 'clocked_out' => '2026-12-29T17:00', 'breaks' => [], 'reason' => 'Checked with Sam', ...$changes];
}

test('a correction needs a reason and shows the original time', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:12:30', '2026-12-29 17:00');

    $this->put(route('records.update', $record), times(['reason' => '']))->assertSessionHasErrors('reason');
    $this->put(route('records.update', $record), times())->assertSessionHasNoErrors();

    expect($record->refresh()->clocked_in_at->format('H:i'))->toBe('09:00');
    $this->get(route('records.show', $record))->assertInertia(fn (Assert $page) => $page
        ->where('history.0.action', 'Corrected')->where('history.0.by', 'Olive Owner')->where('history.0.reason', 'Checked with Sam')
        ->has('history.0.changes', 1)->where('history.0.changes.0.old', 'Tue 29 Dec, 9:12am')->where('history.0.changes.0.new', 'Tue 29 Dec, 9:00am'));

    $this->put(route('records.update', $record), times())->assertSessionHasErrors(['clocked_in' => 'Nothing has changed.']);
});

test('breaks can be corrected, and must fit inside the record', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00:20', '2026-12-29 17:00', [['2026-12-29 12:00:15', '2026-12-29 12:30']]);
    $break = fn (string $start, string $end) => ['start' => "2026-12-29T{$start}", 'end' => "2026-12-29T{$end}"];

    $this->put(route('records.update', $record), times(['breaks' => [$break('12:00', '12:45'), $break('15:00', '15:10')]]))->assertSessionHasNoErrors();
    expect($record->refresh()->breakMinutes())->toBe(55)
        ->and($record->clocked_in_at->format('H:i:s'))->toBe('09:00:20')
        ->and($record->breaks[0]->started_at->format('H:i:s'))->toBe('12:00:15');

    foreach ([[$break('08:00', '09:30')], [$break('12:30', '12:00')], [$break('12:00', '13:00'), $break('12:30', '14:00')]] as $breaks) {
        $this->put(route('records.update', $record), times(['breaks' => $breaks]))->assertSessionHasErrors('breaks');
    }
    expect($record->refresh()->breakMinutes())->toBe(55);
});

test('impossible times are refused', function (array $times) {
    makeRecord($this->sam, '2026-12-28 09:00', '2026-12-28 17:00');
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:01', '2026-12-29 17:00');

    $this->put(route('records.update', $record), times($times))->assertSessionHasErrors('clocked_in');
    expect($record->refresh()->clocked_in_at->format('H:i'))->toBe('09:01');
})->with([
    'out before in' => [['clocked_out' => '2026-12-29T08:00']],
    'in the future' => [['clocked_out' => '2026-12-30T12:01']],
    'overlapping another record' => [['clocked_in' => '2026-12-28T16:00']],
    'no clock-out' => [['clocked_out' => null]],
]);

test('an incomplete record cannot be approved until the owner adds the time', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', null);

    $this->put(route('records.approve', $record))->assertSessionHasErrors('approve');
    $this->put(route('records.update', $record), times());
    $this->put(route('records.approve', $record))->assertSessionHasNoErrors();
    expect($record->refresh()->approved_at)->not->toBeNull();
});

test('an early start must be answered before approval', function (bool $counts, int $countedMinutes) {
    $record = makeRecord(makeShift($this->sam, changes: ['planned_break_minutes' => 0]), '2026-12-29 08:45', '2026-12-29 17:00');
    $this->put(route('records.approve', $record))->assertSessionHasErrors('approve');

    $this->put(route('records.early-starts'), ['ids' => [$record->id], 'counts' => $counts]);
    $this->put(route('records.approve', $record))->assertSessionHasNoErrors();
    expect(app(PayService::class)->countedMinutes($record->refresh()))->toBe($countedMinutes);
})->with(['count' => [true, 495], 'don’t count' => [false, 480]]);

test('a break with no end and a location request block approval', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00');
    $break = $record->breaks()->create(['started_at' => '2026-12-29 12:00']);
    $this->put(route('records.approve', $record))->assertSessionHasErrors('approve');

    $break->update(['ended_at' => '2026-12-29 12:30']);
    $record->update(['is_clock_in_provisional' => true]);
    $this->put(route('records.approve', $record))->assertSessionHasErrors('approve');
});

test('approving together leaves flagged records to be opened', function () {
    $clean = makeRecord(makeShift($this->sam, changes: ['planned_break_minutes' => 0]), '2026-12-29 09:00', '2026-12-29 17:00');
    $late = makeRecord(makeShift($this->sam, '2026-12-28 09:00', '2026-12-28 17:00', ['planned_break_minutes' => 0]), '2026-12-28 09:30', '2026-12-28 17:00');

    $this->put(route('records.approve-many'), ['ids' => [$clean->id, $late->id]]);
    expect($clean->refresh()->approved_at)->not->toBeNull()->and($late->refresh()->approved_at)->toBeNull();

    $this->put(route('records.approve', $late))->assertSessionHasNoErrors();
    $this->get(route('attendance.today'))->assertInertia(fn (Assert $page) => $page->has('toCheck', 0));
    $this->get(route('attendance.index', ['show' => 'not_approved']))->assertInertia(fn (Assert $page) => $page->has('records', 0));
});

test('an approved record is locked until it is reopened with a reason', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00');
    $this->put(route('records.approve', $record));

    $this->put(route('records.update', $record), times(['clocked_out' => '2026-12-29T16:00']))->assertSessionHasErrors('clocked_in');
    $this->put(route('records.reopen', $record), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->put(route('records.reopen', $record), ['reason' => 'Wrong finish'])->assertSessionHasNoErrors();
    $this->put(route('records.update', $record), times(['clocked_out' => '2026-12-29T16:00']))->assertSessionHasNoErrors();

    expect(ChangeLog::query()->whereMorphedTo('subject', $record)->orderBy('id')->pluck('action')->all())->toBe(['record approved', 'record reopened', 'record corrected']);
});

test('a missing record can be added for a shift, once', function () {
    $shift = makeShift($this->sam);
    $input = ['staff_id' => $this->sam->id, 'shift_id' => $shift->id, ...times()];

    $this->get(route('records.create', ['shift' => $shift->id]))->assertInertia(fn (Assert $page) => $page->where('shift.clocked_in', '2026-12-29T09:00'));
    $this->post(route('records.store'), $input)->assertSessionHasNoErrors();
    $record = AttendanceRecord::sole();
    expect($record->shift_id)->toBe($shift->id)->and(ChangeLog::query()->whereMorphedTo('subject', $record)->sole()->action)->toBe('record added');

    $this->post(route('records.store'), $input)->assertSessionHasErrors('clocked_in');
    $this->post(route('records.store'), [...$input, 'staff_id' => makeStaff('Priya Patel')->id])->assertSessionHasErrors('shift_id');
});

test('the repeated hour in autumn is kept when nothing about it changes', function () {
    $this->travelTo('2026-10-26 12:00');
    $shift = makeShift($this->sam, '2026-10-24 22:00', '2026-10-25 06:00');
    // The second 1:30am, after the clocks went back.
    $record = makeRecord($shift, '2026-10-24 22:00', '2026-10-25T06:00:00+00:00', [['2026-10-25T01:30:00+00:00', '2026-10-25T02:00:00+00:00']]);

    $this->put(route('records.update', $record), times([
        'clocked_in' => '2026-10-24T22:00', 'clocked_out' => '2026-10-25T05:50', 'breaks' => [['start' => '2026-10-25T01:30', 'end' => '2026-10-25T02:00']],
    ]))->assertSessionHasNoErrors();

    expect($record->refresh()->breakMinutes())->toBe(30)->and($record->breaks[0]->started_at->utc()->format('H:i'))->toBe('01:30');
});

test('my hours shows corrections and answers, but never pay or other people', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 08:50', '2026-12-29 17:00', [['2026-12-29 12:00', '2026-12-29 12:30']]);
    makeRecord(makeShift(makeStaff('Priya Patel')), '2026-12-29 09:00', '2026-12-29 17:00');
    $hours = fn () => $this->actingAs($this->sam, 'staff')->getJson('/api/hours?week=2026-12-29')->assertOk();

    $hours()->assertJsonCount(1, 'records')
        ->assertJsonPath('counted_minutes', 450)
        ->assertJsonPath('records.0.early_start', 'Waiting')
        ->assertJsonPath('records.0.status.label', 'Ready to approve');

    auth()->shouldUse('web');
    $this->put(route('records.early-starts'), ['ids' => [$record->id], 'counts' => true]);
    $this->put(route('records.update', $record), times(['clocked_in' => '2026-12-29T08:50', 'clocked_out' => '2026-12-29T16:30', 'breaks' => [['start' => '2026-12-29T12:00', 'end' => '2026-12-29T12:30']]]));
    $this->put(route('records.approve', $record));

    $response = $hours()->assertJsonPath('records.0.early_start', 'Approved')
        ->assertJsonPath('records.0.status.label', 'Approved')
        ->assertJsonPath('counted_minutes', 430)
        ->assertJsonPath('records.0.corrections.0.changes.0.old', 'Tue 29 Dec, 5:00pm')
        ->assertJsonPath('records.0.corrections.0.reason', 'Checked with Sam');
    expect($response->content())->not->toContain('pence')->not->toContain('rate');
});

/** Sam works a 9 to 5 shift with a half-hour break, clocking in the app. */
function workShift(string $in = '09:00', string $out = '17:00', bool $takesBreak = true): AttendanceRecord
{
    $sam = test()->sam;
    makeShift($sam);
    test()->travelTo("2026-12-29 {$in}");
    clock('clock-in', $sam)->assertOk();

    if ($takesBreak) {
        test()->travelTo('2026-12-29 12:00');
        clock('break/start', $sam)->assertOk();
        test()->travelTo('2026-12-29 12:30');
        clock('break/end', $sam)->assertOk();
    }

    test()->travelTo("2026-12-29 {$out}");
    clock('clock-out', $sam)->assertOk();

    return AttendanceRecord::sole();
}

function turnOnAutoApproval(): void
{
    test()->sam->locations->first()->update(['auto_approves_records' => true]);
}

test('a finished record with nothing to check is approved automatically when that is on', function () {
    turnOnAutoApproval();
    $record = workShift('09:04', '17:10');

    expect($record->approved_at)->not->toBeNull()
        ->and($record->clocked_in_with)->toBe(ClockMethod::App)
        ->and($record->clocked_out_with)->toBe(ClockMethod::App);

    $this->actingAs($this->owner, 'web')->get(route('records.show', $record))->assertInertia(fn (Assert $page) => $page
        ->where('record.status.value', 'approved')
        ->where('record.clocked_in_with', 'Staff app')
        ->where('history.0.action', 'Approved automatically'));

    // The owner can still reopen it, and it then waits for the owner.
    $this->put(route('records.reopen', $record), ['reason' => 'Wrong break'])->assertSessionHasNoErrors();
    expect($record->refresh()->approved_at)->toBeNull();
});

test('an allowed early clock-in is approved automatically without counting the early time', function (string $in) {
    turnOnAutoApproval();
    $record = workShift($in);

    expect($record->approved_at)->not->toBeNull()
        ->and($record->counts_early_start)->toBeFalse()
        ->and(app(PayService::class)->countedMinutes($record))->toBe(450);
})->with(['08:45', '08:59']);

test('an early start beyond the allowed time still waits, with its question unanswered', function () {
    turnOnAutoApproval();
    makeShift($this->sam, changes: ['planned_break_minutes' => 0]);
    $this->travelTo('2026-12-29 08:45');
    clock('clock-in', $this->sam)->assertOk();
    // The owner then makes the limit shorter.
    $this->sam->locations->first()->update(['earliest_clock_in_minutes' => 10]);
    $this->travelTo('2026-12-29 17:00');
    clock('clock-out', $this->sam)->assertOk();

    expect(AttendanceRecord::sole())->approved_at->toBeNull()->counts_early_start->toBeNull();
});

test('records wait for the owner while automatic approval is off', function () {
    expect(workShift()->approved_at)->toBeNull();
});

test('automatic approval leaves anything to check for the owner', function (string $in, string $out, bool $takesBreak) {
    turnOnAutoApproval();

    expect(workShift($in, $out, $takesBreak)->approved_at)->toBeNull();
})->with([
    'early and left early' => ['08:50', '16:59', true],
    'late' => ['09:06', '17:00', true],
    'left early' => ['09:00', '16:59', true],
    'finished late' => ['09:00', '17:16', true],
    'no break' => ['09:00', '17:00', false],
]);

test('automatic approval leaves unplanned work, location requests and waiting requests for the owner', function () {
    turnOnAutoApproval();
    clock('clock-in', $this->sam, changes: ['without_shift' => true])->assertOk();
    $this->travelTo('2026-12-30 15:00');
    clock('clock-out', $this->sam)->assertOk();

    $priya = makeStaff('Priya Patel');
    makeShift($priya, '2026-12-31 09:00', '2026-12-31 17:00', ['planned_break_minutes' => 0]);
    $this->travelTo('2026-12-31 09:00');
    clock('clock-in', $priya)->assertOk();
    $this->postJson('/api/requests', ['type' => 'other', 'day' => '2026-12-31', 'message' => 'Can you check today?'])->assertSuccessful();
    $this->travelTo('2026-12-31 17:00');
    clock('clock-out', $priya)->assertOk();

    $casey = makeStaff('Casey Brown');
    makeShift($casey, '2027-01-04 09:00', '2027-01-04 17:00', ['planned_break_minutes' => 0]);
    $this->travelTo('2027-01-04 09:00');
    clock('clock-in', $casey)->assertOk();
    $this->travelTo('2027-01-04 17:00');
    $this->postJson('/api/requests/location', ['action' => 'clock-out'])->assertSuccessful();

    expect(AttendanceRecord::whereNotNull('clocked_out_at')->count())->toBe(3)
        ->and(AttendanceRecord::whereNotNull('approved_at')->count())->toBe(0);
});

test('a time entered by the owner or a manager is marked as entered by hand', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:12', '2026-12-29 17:00', changes: ['clocked_in_with' => ClockMethod::App, 'clocked_out_with' => ClockMethod::Kiosk]);
    $this->put(route('records.update', $record), times())->assertSessionHasNoErrors();

    expect($record->refresh()->clocked_in_with)->toBe(ClockMethod::Owner)->and($record->clocked_out_with)->toBe(ClockMethod::Kiosk);
    // Whoever is looking, manager or owner.
    $this->get(route('records.show', $record))->assertInertia(fn (Assert $page) => $page->where('record.clocked_in_with', 'Entered by hand'));
});

test('an added record must be at the shift’s location, or one the person is assigned to', function () {
    $shift = makeShift($this->sam);
    $other = makeLocation('Station Road');
    $input = ['staff_id' => $this->sam->id, ...times()];

    $this->post(route('records.store', $other), [...$input, 'shift_id' => $shift->id])->assertSessionHasErrors('shift_id');
    $this->post(route('records.store', $other), $input)->assertSessionHasErrors(['staff_id' => 'This person is not assigned to this location.']);
    expect(AttendanceRecord::count())->toBe(0);

    $this->sam->locations()->attach($other);
    $this->post(route('records.store', $other), $input)->assertSessionHasNoErrors();
    expect(AttendanceRecord::sole()->location_id)->toBe($other->id);
});

test('a record of another location is not found', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00');
    $other = makeLocation('Station Road');
    $this->sam->locations()->attach($other);

    $this->get(route('records.show', [$other, $record]))->assertNotFound();
    $this->put(route('records.update', [$other, $record]), times(['clocked_out' => '2026-12-29T16:00']))->assertNotFound();
    $this->put(route('records.approve', [$other, $record]))->assertNotFound();
    $this->put(route('records.reopen', [$other, $record]), ['reason' => 'Wrong'])->assertNotFound();
    $this->put(route('records.move', [$other, $record]), ['location_id' => $other->id, 'reason' => 'Wrong'])->assertNotFound();
    // Together, records of another location are left out.
    $this->put(route('records.approve-many', $other), ['ids' => [$record->id]]);

    expect($record->refresh()->approved_at)->toBeNull()->and($record->clocked_out_at->format('H:i'))->toBe('17:00');
});

test('automatic approval is on only where it was turned on', function () {
    $other = makeLocation('Station Road');
    $other->update(['auto_approves_records' => true]);

    expect(workShift()->approved_at)->toBeNull();
});

test('a record at the wrong location can be moved, with a reason', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 08:45', '2026-12-29 17:00', changes: ['counts_early_start' => true]);
    $right = makeLocation('Station Road');
    $this->sam->locations()->attach([$right->id, ($closed = makeLocation('Closed shop'))->id]);
    $closed->update(['is_active' => false]);
    $request = StaffRequest::query()->create(['staff_id' => $this->sam->id, 'location_id' => $record->location_id, 'attendance_record_id' => $record->id, 'type' => RequestType::Other, 'day' => '2026-12-29', 'message' => 'Wrong place']);

    $this->get(route('records.show', $record))->assertInertia(fn (Assert $page) => $page
        ->where('otherLocations', [['id' => $right->id, 'name' => 'Station Road']]));
    $this->put(route('records.move', $record), ['location_id' => $right->id, 'reason' => ''])->assertSessionHasErrors('reason');
    $this->put(route('records.move', $record), ['location_id' => $right->id, 'reason' => 'Covered there'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('records.show', [$right, $record]));

    expect($record->refresh())->location_id->toBe($right->id)->shift_id->toBeNull()->counts_early_start->toBeNull()
        ->and($record->clocked_in_at->format('H:i'))->toBe('08:45')
        ->and($request->refresh()->location_id)->toBe($right->id);
    $this->get(route('records.show', [$right, $record]))->assertInertia(fn (Assert $page) => $page
        ->where('history.0.action', 'Moved to another location')->where('history.0.reason', 'Covered there')
        ->where('history.0.changes', [['label' => 'Location', 'old' => 'High Street', 'new' => 'Station Road']]));
});

test('a record cannot be moved once approved, or to a place the person does not work', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00');
    $other = makeLocation('Station Road');
    $move = fn (int $locationId) => $this->put(route('records.move', $record), ['location_id' => $locationId, 'reason' => 'Covered there']);

    $move($other->id)->assertSessionHasErrors('location_id');
    $move($record->location_id)->assertSessionHasErrors('location_id');
    $this->sam->locations()->attach($other);
    $record->update(['approved_at' => now()]);
    $move($other->id)->assertSessionHasErrors();

    expect($record->refresh()->location_id)->not->toBe($other->id)->and($record->shift_id)->not->toBeNull();
});

test('a manager’s own hours wait for approval, unless the owner allows it for them', function (array $login, bool $managesLocation, bool $isApproved) {
    turnOnAutoApproval();
    $this->sam->update(['email' => 'sam@example.com']);
    $locations = $managesLocation ? [$this->sam->locations->first()] : [];
    User::factory()->manager(...$locations)->create($login + ['staff_id' => $this->sam->id]);

    expect(workShift()->approved_at !== null)->toBe($isApproved);
})->with([
    'not allowed' => [[], true, false],
    'not allowed, linked by email' => [['staff_id' => null, 'email' => 'sam@example.com'], true, false],
    'allowed' => [['auto_approves_own_hours' => true], true, true],
    'access ended' => [[], false, true],
]);

test('someone else’s hours are still approved automatically when their manager’s wait', function () {
    turnOnAutoApproval();
    User::factory()->manager($this->sam->locations->first())->create(['staff_id' => makeStaff('Morgan Miles')->id]);

    expect(workShift()->approved_at)->not->toBeNull();
});

/** What the record's page shows, as the page would send it back. */
function shownVersion(AttendanceRecord $record): string
{
    return test()->get(route('records.show', $record))->viewData('page')['props']['record']['version'];
}

const CHANGED = ['version' => 'This record changed since you opened it. Check the times below, then try again.'];

test('a record can’t be added over one still open, even at another location', function () {
    $station = makeLocation('Station Road');
    $priya = makeStaff('Priya Patel', [makePayType(), makePayType(location: $station)]);
    makeRecord($priya, '2026-12-30 08:00', null, changes: ['location_id' => $station->id]);
    $add = fn (string $in, string $out) => $this->post(route('records.store'), ['staff_id' => $priya->id, ...times(['clocked_in' => "2026-12-30T{$in}", 'clocked_out' => "2026-12-30T{$out}"])]);
    $problem = 'These times overlap another record for this person.';

    $add('09:00', '10:00')->assertSessionHasErrors(['clocked_in' => $problem]);
    $add('07:00', '08:30')->assertSessionHasErrors(['clocked_in' => $problem]);
    $add('06:00', '08:00')->assertSessionHasNoErrors();
    expect(AttendanceRecord::query()->count())->toBe(2);
});

test('an open record’s clock-in can’t be moved over another record', function () {
    makeRecord($this->sam, '2026-12-30 08:00', '2026-12-30 09:00');
    $open = makeRecord($this->sam, '2026-12-30 10:00', null);

    $this->put(route('records.update', $open), times(['clocked_in' => '2026-12-30T07:00', 'clocked_out' => null]))->assertSessionHasErrors('clocked_in');
    $this->put(route('records.update', $open), times(['clocked_in' => '2026-12-30T09:00', 'clocked_out' => null]))->assertSessionHasNoErrors();
});

test('a forgotten clock-out doesn’t stop later records, but overlapping hours can’t both be approved', function () {
    $forgotten = makeRecord(makeShift($this->sam, '2026-12-28 09:00', '2026-12-28 17:00'), '2026-12-28 09:00', null);
    $add = fn (string $in, string $out) => $this->post(route('records.store'), ['staff_id' => $this->sam->id, ...times(['clocked_in' => $in, 'clocked_out' => $out])]);
    $add('2026-12-28T08:00', '2026-12-28T10:00')->assertSessionHasErrors('clocked_in');
    $add('2026-12-29T09:00', '2026-12-29T17:00')->assertSessionHasNoErrors();
    $later = AttendanceRecord::query()->latest('id')->first();

    // They clock out late, after the added record.
    clock('clock-out', $this->sam)->assertOk();
    $this->actingAs($this->owner);
    $this->put(route('records.approve', $later))->assertSessionHasErrors(['approve' => 'These times overlap another record for this person. Correct one of them first.']);
    $this->put(route('records.approve-many'), ['ids' => [$later->id]])->assertSessionHasNoErrors();
    expect($later->refresh()->approved_at)->toBeNull();

    $this->put(route('records.update', $forgotten), times(['clocked_in' => '2026-12-28T09:00', 'clocked_out' => '2026-12-28T17:00']))->assertSessionHasNoErrors();
    $this->put(route('records.approve', $later))->assertSessionHasNoErrors();
});

test('a correction from an old page is refused, so it can’t undo someone else’s', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:12', '2026-12-29 17:00', [['2026-12-29 12:00', '2026-12-29 12:30']]);
    $breaks = [['start' => '2026-12-29T12:00', 'end' => '2026-12-29T12:30']];
    $version = shownVersion($record);
    $this->put(route('records.update', $record), times(['breaks' => $breaks, 'version' => $version]))->assertSessionHasNoErrors();

    $this->put(route('records.update', $record), times(['clocked_in' => '2026-12-29T09:12', 'clocked_out' => '2026-12-29T16:00', 'breaks' => $breaks, 'version' => $version]))->assertSessionHasErrors(CHANGED);
    expect($record->refresh()->clocked_in_at->format('H:i'))->toBe('09:00')->and($record->clocked_out_at->format('H:i'))->toBe('17:00');

    // From the new page it works.
    $this->put(route('records.update', $record), times(['clocked_out' => '2026-12-29T16:00', 'breaks' => $breaks, 'version' => shownVersion($record)]))->assertSessionHasNoErrors();
});

test('only the times someone saw can be approved', function (Closure $change) {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 08:50', '2026-12-29 17:00', [['2026-12-29 12:00', '2026-12-29 12:30']], ['counts_early_start' => false]);
    $version = shownVersion($record);
    $change($record);

    $this->put(route('records.approve', $record), ['version' => $version])->assertSessionHasErrors(CHANGED);
    expect($record->refresh()->approved_at)->toBeNull();

    $this->put(route('records.approve', $record), ['version' => shownVersion($record)])->assertSessionHasNoErrors();
    expect($record->refresh()->approved_at)->not->toBeNull();
})->with([
    'clock-out' => [fn (AttendanceRecord $record) => $record->update(['clocked_out_at' => '2026-12-29 18:00'])],
    'break' => [fn (AttendanceRecord $record) => $record->breaks()->first()->update(['ended_at' => '2026-12-29 13:00'])],
    'early start' => [fn (AttendanceRecord $record) => $record->update(['counts_early_start' => true])],
]);

test('approving several leaves any that changed since the list was opened', function () {
    [$same, $changed] = collect(['2026-12-28', '2026-12-29'])->map(fn (string $day) => makeRecord(makeShift($this->sam, "{$day} 09:00", "{$day} 17:00", ['planned_break_minutes' => 0]), "{$day} 09:00", "{$day} 17:00"))->all();
    $rows = collect($this->get(route('attendance.index', ['date' => '2026-12-28']))->viewData('page')['props']['records']);
    $changed->update(['clocked_out_at' => '2026-12-29 17:10']);

    $this->put(route('records.approve-many'), ['ids' => $rows->pluck('id')->all(), 'versions' => $rows->pluck('version', 'id')->all()])
        ->assertInertiaFlash('toast.message', '1 approved. 1 must be opened first.');
    expect($same->refresh()->approved_at)->not->toBeNull()->and($changed->refresh()->approved_at)->toBeNull();
});

test('a double-click approves and answers an early start once', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 08:50', '2026-12-29 17:00');
    $service = app(RecordService::class);
    // Two requests that both read the record before either saved it.
    [$first, $second] = [AttendanceRecord::sole(), AttendanceRecord::sole()];

    $service->answerEarlyStart($first, false);
    $service->answerEarlyStart($second, false);
    $service->approve($first);
    $service->approve($second);

    expect(ChangeLog::query()->whereMorphedTo('subject', $record)->oldest('id')->pluck('action')->all())->toBe(['early start answered', 'record approved']);
});
