<?php

use App\Enums\RequestStatus;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-29 17:30');
    $this->sam = makeStaff();
});

function sendRequest(Staff $staff, array $changes = []): TestResponse
{
    return test()->actingAs($staff, 'staff')->postJson('/api/requests', [
        'type' => 'forgot_clock_out', 'day' => '2026-12-29', 'time' => '17:05', 'message' => 'Left in a hurry', ...$changes,
    ]);
}

function answerRequest(string $decision, ?string $time = null, ?string $note = null): TestResponse
{
    return test()->actingAs(User::query()->first() ?? User::factory()->create())
        ->put(route('requests.update', StaffRequest::query()->latest('id')->first()), ['decision' => $decision, 'time' => $time, 'note' => $note]);
}

test('a forgotten clock-out can be accepted', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', null);
    sendRequest($this->sam)->assertOk()->assertJsonPath('requests.0.status.label', 'Waiting');

    $this->actingAs(User::factory()->create())->get(route('attendance.today'))->assertInertia(fn (Assert $page) => $page
        ->has('requests', 1)->where('requests.0.staff', 'Sam Shaw')->where('requests.0.record.id', $record->id));

    answerRequest('accept', '17:05', 'Thanks')->assertSessionHasNoErrors();
    expect($record->refresh()->clocked_out_at->format('Y-m-d H:i'))->toBe('2026-12-29 17:05')
        ->and($record->is_open)->toBeNull()
        ->and(ChangeLog::query()->firstWhere('action', 'record corrected')->reason)->toBe('Thanks');
    $this->actingAs($this->sam, 'staff')->getJson('/api/requests')->assertJsonPath('requests.0.status.value', 'accepted')->assertJsonPath('requests.0.owner_note', 'Thanks');

    answerRequest('reject')->assertSessionHasErrors('request');
});

test('the owner can change the time before accepting', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', null);
    sendRequest($this->sam);

    answerRequest('accept', '08:00')->assertSessionHasErrors('time');
    answerRequest('accept', '16:45')->assertSessionHasNoErrors();
    expect($record->refresh()->clocked_out_at->format('H:i'))->toBe('16:45')
        ->and(StaffRequest::sole()->status)->toBe(RequestStatus::Changed);
});

test('a night shift clock-out is on the next day', function () {
    $record = makeRecord(makeShift($this->sam, '2026-12-28 22:00', '2026-12-29 06:00'), '2026-12-28 22:00', null);
    sendRequest($this->sam, ['day' => '2026-12-28', 'time' => '06:10']);

    answerRequest('accept', '06:10');
    expect($record->refresh()->clocked_out_at->format('Y-m-d H:i'))->toBe('2026-12-29 06:10');
});

test('a forgotten clock-in fixes the record, or makes one for the shift', function () {
    makeShift($this->sam);
    sendRequest($this->sam, ['type' => 'forgot_clock_in', 'time' => '09:00']);
    answerRequest('accept', '09:00')->assertSessionHasNoErrors();

    $record = AttendanceRecord::sole();
    expect($record->clocked_in_at->format('H:i'))->toBe('09:00')->and($record->clocked_out_at)->toBeNull()->and($record->is_open)->toBeNull()
        ->and(StaffRequest::sole()->attendance_record_id)->toBe($record->id);

    sendRequest($this->sam, ['type' => 'forgot_clock_in', 'time' => '08:55']);
    answerRequest('accept', '08:55');
    expect(AttendanceRecord::sole()->clocked_in_at->format('H:i'))->toBe('08:55');
});

test('a time request with nothing to change is not silently accepted', function () {
    sendRequest($this->sam);
    answerRequest('accept', '17:05')->assertSessionHasErrors('time');
    sendRequest($this->sam, ['type' => 'forgot_clock_in']);
    answerRequest('accept', '17:05')->assertSessionHasErrors('time');

    expect(AttendanceRecord::count())->toBe(0)->and(StaffRequest::query()->where('status', 'waiting')->count())->toBe(2);
});

test('after a failed location check the person can carry on with their shift', function () {
    makeShift($this->sam);
    $this->travelTo('2026-12-29 09:00');
    clock('clock-in', $this->sam, 400)->assertJsonValidationErrorFor('too_far');
    $send = fn (array $input) => $this->actingAs($this->sam, 'staff')->postJson('/api/requests/location', $input);

    $send(['action' => 'clock-in', 'latitude' => 51.52, 'longitude' => -0.1278, 'accuracy' => 10, 'message' => 'Round the back'])
        ->assertOk()->assertJsonPath('situation', 'working')->assertJsonPath('record.is_waiting', true);
    $send(['action' => 'clock-in'])->assertOk();
    expect(StaffRequest::count())->toBe(1)->and(AttendanceRecord::sole()->clock_in_distance_metres)->toBeGreaterThan(1000);

    $this->travelTo('2026-12-29 17:00');
    clock('clock-out', $this->sam)->assertOk()->assertJsonPath('situation', 'finished');
    expect(array_column($this->actingAs(User::factory()->create())->get(route('attendance.today'))->inertiaProps('toCheck.0.flags'), 'value'))->toContain('location_not_confirmed');

    answerRequest('accept', '09:00');
    expect(AttendanceRecord::sole()->is_clock_in_provisional)->toBeFalse()->and(StaffRequest::sole()->status)->toBe(RequestStatus::Accepted);
});

test('rejecting a provisional clock-in frees the shift and never counts the record', function () {
    $shift = makeShift($this->sam);
    $this->travelTo('2026-12-29 09:00');
    $this->actingAs($this->sam, 'staff')->postJson('/api/requests/location', ['action' => 'clock-in']);

    answerRequest('reject', note: 'You were at home');
    $record = AttendanceRecord::sole();
    expect($record->rejected_at)->not->toBeNull()->and($record->shift_id)->toBeNull();

    $this->actingAs($this->sam, 'staff')->getJson('/api/home')->assertJsonPath('situation', 'ready');
    clock('clock-in', $this->sam)->assertJsonPath('situation', 'working');
    expect(AttendanceRecord::query()->where('shift_id', $shift->id)->count())->toBe(1);
});

test('rejecting a provisional clock-out leaves the record incomplete', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', null);
    $this->actingAs($this->sam, 'staff')->postJson('/api/requests/location', ['action' => 'clock-out'])->assertJsonPath('situation', 'finished');

    answerRequest('reject');
    expect($record->refresh()->clocked_out_at)->toBeNull()->and($record->is_open)->toBeNull();
});

test('someone at an unknown place with several locations must choose one', function () {
    $second = makeLocation('Station Road');
    $this->sam->locations()->attach($second);
    $send = fn (array $input = []) => $this->actingAs($this->sam, 'staff')->postJson('/api/requests/location', ['action' => 'clock-in', 'without_shift' => true, ...$input]);

    $send()->assertJsonValidationErrorFor('location_id');
    $send(['location_id' => 999])->assertJsonValidationErrorFor('location_id');
    $send(['location_id' => $second->id])->assertOk()->assertJsonPath('record.location', 'Station Road');
});

test('a location request cannot be used to start too early', function () {
    makeShift($this->sam);
    $this->travelTo('2026-12-29 08:30');
    $this->actingAs($this->sam, 'staff')->postJson('/api/requests/location', ['action' => 'clock-in'])->assertJsonValidationErrorFor('too_early');
});

test('staff see only their own requests', function () {
    sendRequest(makeStaff('Priya Patel'), ['type' => 'other']);

    $this->actingAs($this->sam, 'staff')->getJson('/api/requests')->assertJsonCount(0, 'requests')->assertJsonCount(4, 'types');
    sendRequest($this->sam, ['message' => '', 'time' => null, 'day' => '2026-12-30'])->assertJsonValidationErrors(['message', 'time', 'day']);

    // The test helper makes staff the default login; a real admin page always uses the owner's.
    auth()->shouldUse('web');
    $this->put(route('requests.update', StaffRequest::sole()), ['decision' => 'accept'])->assertRedirect(route('login'));
});

test('a location request can name another of their locations than the shift’s', function () {
    $second = makeLocation('Station Road');
    $this->sam->locations()->attach($second);
    makeShift($this->sam);
    $this->travelTo('2026-12-29 09:00');

    $this->actingAs($this->sam, 'staff')->postJson('/api/requests/location', ['action' => 'clock-in', 'location_id' => $second->id])
        ->assertOk()->assertJsonPath('record.location', 'Station Road')->assertJsonPath('record.shift', null);
});

/** @return list<int> */
function requestsAt(Location $location): array
{
    return array_column(test()->actingAs(User::query()->first() ?? User::factory()->create(), 'web')->get(route('attendance.today', $location))->inertiaProps('requests'), 'id');
}

test('a request belongs to the location of its record, and is not found at another', function () {
    $other = makeLocation('Station Road');
    $this->sam->locations()->attach($other);
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', null);
    sendRequest($this->sam)->assertOk();
    $request = StaffRequest::sole();

    expect($request->location_id)->toBe($record->location_id)
        ->and(requestsAt($record->location))->toBe([$request->id])
        ->and(requestsAt($other))->toBe([]);
    $this->put(route('requests.update', [$other, $request]), ['decision' => 'reject'])->assertNotFound();
    expect($request->refresh()->status)->toBe(RequestStatus::Waiting);
});

test('a request about the only shift that day belongs to the shift’s location', function () {
    $other = makeLocation('Station Road');
    $this->sam->locations()->attach($other);
    makeShift($this->sam, changes: ['location_id' => $other->id]);
    sendRequest($this->sam, ['type' => 'forgot_clock_in', 'time' => '09:00']);

    expect(StaffRequest::sole()->location_id)->toBe($other->id);
});

test('a request that could be about two locations is shown at both, until one answers', function () {
    [$high, $station, $unrelated] = [$this->sam->locations->first(), makeLocation('Station Road'), makeLocation('Not theirs')];
    $this->sam->locations()->attach($station);
    makeRecord(makeShift($this->sam, '2026-12-29 08:00', '2026-12-29 11:00'), '2026-12-29 08:00', '2026-12-29 11:00');
    $second = makeRecord(makeShift($this->sam, '2026-12-29 12:00', '2026-12-29 17:00', ['location_id' => $station->id]), '2026-12-29 12:00', '2026-12-29 17:00');
    sendRequest($this->sam)->assertOk();
    $request = StaffRequest::sole();

    expect($request)->location_id->toBeNull()->attendance_record_id->toBeNull()
        ->and(requestsAt($high))->toBe([$request->id])
        ->and(requestsAt($station))->toBe([$request->id])
        ->and(requestsAt($unrelated))->toBe([]);

    // The answer changes the record of the location that gave it.
    $this->put(route('requests.update', [$station, $request]), ['decision' => 'accept', 'time' => '17:05'])->assertSessionHasNoErrors();
    expect($request->refresh())->location_id->toBe($station->id)->attendance_record_id->toBe($second->id)
        ->and($second->refresh()->clocked_out_at->format('H:i'))->toBe('17:05')
        ->and(requestsAt($high))->toBe([]);
    $this->put(route('requests.update', [$high, $request]), ['decision' => 'reject'])->assertNotFound();
});
