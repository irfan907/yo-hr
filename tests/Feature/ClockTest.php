<?php

use App\Models\AttendanceRecord;
use App\Models\Shift;
use App\Models\User;
use App\Modules\Business\TestTools;
use Illuminate\Database\UniqueConstraintViolationException;

beforeEach(function () {
    $this->travelTo('2026-12-29 08:50');
    $this->location = makeLocation();
    $this->sam = makeStaff();
});

test('a person clocks in and out with the server’s time', function () {
    $shift = makeShift($this->sam);
    $this->actingAs($this->sam, 'staff')->getJson('/api/home')->assertJsonPath('situation', 'ready')->assertJsonPath('shift.start', '09:00');

    clock('clock-in', $this->sam)->assertOk()
        ->assertJsonPath('situation', 'working')->assertJsonPath('record.clocked_in', '08:50')->assertJsonPath('record.location', 'High Street');

    $this->travelTo('2026-12-29 17:06');
    clock('clock-out', $this->sam)->assertOk()->assertJsonPath('situation', 'finished')->assertJsonPath('record.clocked_out', '17:06');

    $record = AttendanceRecord::sole();
    expect($record->shift_id)->toBe($shift->id)
        ->and($record->day->toDateString())->toBe('2026-12-29')
        ->and($record->is_open)->toBeNull();
});

test('the clock-in distance is enforced both ways', function () {
    makeShift($this->sam);

    clock('clock-in', $this->sam, 101)->assertUnprocessable()->assertJsonPath('errors.too_far.0', 'You are 101 metres from High Street. You need to be within 100 metres.');
    expect(AttendanceRecord::count())->toBe(0);

    clock('clock-in', $this->sam, 99)->assertOk();
    clock('clock-out', $this->sam, 2500)->assertJsonPath('errors.too_far.0', 'You are 2.5 km from High Street. You need to be within 100 metres.');
    expect(AttendanceRecord::sole()->is_open)->toBeTrue();
});

test('an unsure phone is told to move, unless it is clearly too far away', function () {
    makeShift($this->sam);

    clock('clock-in', $this->sam, 50, ['accuracy' => 400])->assertJsonValidationErrorFor('inaccurate');
    clock('clock-in', $this->sam, 5000, ['accuracy' => 400])->assertJsonValidationErrorFor('too_far');
});

test('clock-in opens 15 minutes before the shift', function () {
    makeShift($this->sam);

    $this->travelTo('2026-12-29 08:44');
    $this->actingAs($this->sam, 'staff')->getJson('/api/home')->assertJsonPath('situation', 'too_early')->assertJsonPath('shift.opens_at', '08:45');
    clock('clock-in', $this->sam)->assertJsonPath('errors.too_early.0', 'You can clock in from 8:45am.');
    clock('clock-in', $this->sam, changes: ['without_shift' => true])->assertJsonValidationErrorFor('too_early');

    $this->travelTo('2026-12-29 08:45');
    clock('clock-in', $this->sam)->assertOk();
});

test('a shift can be started until its planned finish', function () {
    makeShift($this->sam);

    $this->travelTo('2026-12-29 16:59');
    $this->actingAs($this->sam, 'staff')->getJson('/api/home')->assertJsonPath('situation', 'ready');
    $this->travelTo('2026-12-29 17:00');
    $this->getJson('/api/home')->assertJsonPath('situation', 'no_shift');
});

test('two quick taps create one clock-in', function () {
    makeShift($this->sam);

    clock('clock-in', $this->sam)->assertOk();
    clock('clock-in', $this->sam)->assertOk()->assertJsonPath('situation', 'working');
    expect(AttendanceRecord::count())->toBe(1);

    // Even if both requests get past the first check, the database allows only one.
    expect(fn () => AttendanceRecord::sole()->replicate(['shift_id'])->save())->toThrow(UniqueConstraintViolationException::class);
});

test('overlapping shifts use the location where the person is standing', function () {
    $stationRoad = makeLocation('Station Road');
    $stationRoad->update(['latitude' => 51.53]);
    $this->sam->locations()->attach($stationRoad);
    makeShift($this->sam);
    $second = makeShift($this->sam, changes: ['location_id' => $stationRoad->id]);

    clock('clock-in', $this->sam, at: $stationRoad)->assertJsonPath('record.location', 'Station Road');
    expect(AttendanceRecord::sole()->shift_id)->toBe($second->id);
});

test('someone without a shift must confirm, and be at one of their locations', function () {
    makeShift($this->sam, changes: ['published_at' => null]);

    clock('clock-in', $this->sam)->assertJsonValidationErrorFor('no_shift');
    clock('clock-in', $this->sam, 300, ['without_shift' => true])->assertJsonValidationErrorFor('too_far');
    clock('clock-in', $this->sam, changes: ['without_shift' => true])->assertOk()->assertJsonPath('record.shift', null);
    expect(AttendanceRecord::sole()->day->toDateString())->toBe('2026-12-29');
});

test('a night shift is one record on the day it started', function () {
    makeShift($this->sam, '2026-12-31 22:00', '2027-01-01 06:00');
    $this->travelTo('2026-12-31 21:55');
    clock('clock-in', $this->sam)->assertOk();

    $this->travelTo('2027-01-01 00:30');
    $this->actingAs($this->sam, 'staff')->getJson('/api/home')->assertJsonPath('situation', 'working')->assertJsonPath('record.worked_minutes', 155);

    $this->travelTo('2027-01-01 06:00');
    clock('clock-out', $this->sam)->assertOk();
    expect(AttendanceRecord::sole()->day->toDateString())->toBe('2026-12-31');
});

test('after clock-in, the shift, person and location are protected', function () {
    $shift = makeShift($this->sam);
    clock('clock-in', $this->sam);
    $this->actingAs(User::factory()->create());

    $this->delete(route('shifts.destroy', $shift))->assertSessionHasErrors('clocked_in');
    $this->put(route('shifts.update', $shift), [
        'staff_id' => $this->sam->id, 'location_id' => $this->location->id, 'day' => '2026-12-29', 'start' => '10:00', 'end' => '17:00', 'planned_break_minutes' => 0,
    ])->assertSessionHasErrors('clocked_in');
    $this->patch(route('staff.status', $this->sam), ['is_active' => false])->assertSessionHasErrors('is_active');
    $this->patch(route('locations.status', $this->location), ['is_active' => false])->assertSessionHasErrors('is_active');

    expect($shift->refresh()->starts_at->format('H:i'))->toBe('09:00')->and($this->sam->refresh()->is_active)->toBeTrue();
});

test('an owner session cannot clock in', function () {
    $this->actingAs(User::factory()->create())->postJson('/api/clock-in')->assertUnauthorized();
});

test('a test copy can pretend another time and place', function () {
    config(['app.test_tools' => true]);
    makeShift($this->sam, '2027-01-05 09:00', '2027-01-05 17:00');
    $this->actingAs($owner = User::factory()->create());

    $this->put(route('test-tools.time'), ['time' => '2027-01-05T08:55'])->assertRedirect();
    $this->put(route('test-tools.place'), ['place' => (string) $this->location->id])->assertRedirect();
    clock('clock-in', $this->sam, 9000)->assertOk()->assertJsonPath('record.clocked_in', '08:55');

    $this->actingAs($owner)->put(route('test-tools.place'), ['place' => 'far_away']);
    clock('clock-out', $this->sam)->assertJsonValidationErrorFor('too_far');
    $this->actingAs($owner)->put(route('test-tools.time'), ['time' => null]);
    expect(TestTools::isPretendingTime())->toBeFalse()->and(now()->toDateString())->toBe('2026-12-29');
});

test('test tools never work in production', function () {
    config(['app.test_tools' => true]);
    TestTools::pretendPlace('far_away');
    app()->detectEnvironment(fn () => 'production');
    makeShift($this->sam);

    $this->actingAs(User::factory()->create())->get(route('test-tools.edit'))->assertNotFound();
    clock('clock-in', $this->sam)->assertOk();
});

test('breaks can be taken more than once, and clocking out ends an open one', function () {
    makeShift($this->sam);
    $this->travelTo('2026-12-29 09:00');
    clock('clock-in', $this->sam);

    $this->travelTo('2026-12-29 11:00');
    $this->postJson('/api/break/start')->assertOk()->assertJsonPath('situation', 'on_break');
    $this->postJson('/api/break/start')->assertOk();
    $this->travelTo('2026-12-29 11:15:40');
    $this->postJson('/api/break/end')->assertJsonPath('situation', 'working')->assertJsonPath('record.breaks.0.minutes', 15)->assertJsonPath('record.worked_minutes', 120);
    $this->postJson('/api/break/end')->assertOk();

    $this->travelTo('2026-12-29 16:50');
    $this->postJson('/api/break/start');
    $this->travelTo('2026-12-29 17:00');
    clock('clock-out', $this->sam)->assertJsonPath('situation', 'finished')->assertJsonPath('record.breaks.1.end', '17:00');

    expect(AttendanceRecord::sole()->breaks)->toHaveCount(2)
        ->and(AttendanceRecord::sole()->breakMinutes())->toBe(25)
        ->and(AttendanceRecord::sole()->workedMinutes())->toBe(455);
});

test('a missed clock-out does not block the next shift', function () {
    makeShift($this->sam);
    $second = makeShift($this->sam, '2026-12-30 09:00', '2026-12-30 17:00');
    clock('clock-in', $this->sam);
    $this->postJson('/api/break/start');
    $first = AttendanceRecord::sole();

    // Before the finish, and until the next shift can start, only this record can be used.
    $this->travelTo('2026-12-29 23:00');
    $this->getJson('/api/home')->assertJsonPath('situation', 'on_break')->assertJsonPath('shift', null);
    clock('clock-in', $this->sam)->assertOk();
    expect(AttendanceRecord::count())->toBe(1);

    $this->travelTo('2026-12-30 08:55');
    $this->getJson('/api/home')->assertJsonPath('record.id', $first->id)->assertJsonPath('shift.day', '2026-12-30');
    clock('clock-in', $this->sam)->assertJsonPath('situation', 'working')->assertJsonPath('record.clocked_in', '08:55');

    expect($first->refresh()->clocked_out_at)->toBeNull()
        ->and($first->is_open)->toBeNull()
        ->and(AttendanceRecord::query()->firstWhere('is_open', true)->shift_id)->toBe($second->id);
});

test('a person can still clock out late', function () {
    makeShift($this->sam);
    clock('clock-in', $this->sam);

    $this->travelTo('2026-12-29 20:10');
    clock('clock-out', $this->sam)->assertOk()->assertJsonPath('record.clocked_out', '20:10');
});

test('someone covering at another of their locations is recorded there, without a shift', function () {
    $stationRoad = makeLocation('Station Road');
    $stationRoad->update(['latitude' => 51.53]);
    $this->sam->locations()->attach($stationRoad);
    $shift = makeShift($this->sam);

    clock('clock-in', $this->sam, at: $stationRoad)->assertOk()->assertJsonPath('record.location', 'Station Road')->assertJsonPath('record.shift', null);
    expect(AttendanceRecord::sole()->shift_id)->toBeNull();

    // Their own shift can still be started afterwards.
    $this->travelTo('2026-12-29 12:00');
    clock('clock-out', $this->sam, at: $stationRoad)->assertOk();
    clock('clock-in', $this->sam)->assertOk()->assertJsonPath('record.location', 'High Street');
    expect(AttendanceRecord::query()->firstWhere('is_open', true)->shift_id)->toBe($shift->id);
});

test('covering never replaces a shift the person might be at', function (int $metresFromShift, int $accuracy, string $problem) {
    $nextDoor = makeLocation('Next Door');
    $nextDoor->update(['latitude' => $this->location->latitude + 180 / 111195]);
    $this->sam->locations()->attach($nextDoor);
    makeShift($this->sam);

    clock('clock-in', $this->sam, $metresFromShift, ['accuracy' => $accuracy])->assertJsonValidationErrorFor($problem);
    expect(AttendanceRecord::count())->toBe(0);
})->with([
    'the phone could still be at the shift' => [130, 60, 'too_far'],
    'near neither location' => [400, 10, 'too_far'],
]);

test('covering needs a location the person is assigned to', function () {
    $stationRoad = makeLocation('Station Road');
    $stationRoad->update(['latitude' => 51.53]);
    makeShift($this->sam);

    clock('clock-in', $this->sam, at: $stationRoad)->assertJsonValidationErrorFor('too_far');
});

test('a forgotten clock-out does not stop someone covering elsewhere', function () {
    $stationRoad = makeLocation('Station Road');
    $stationRoad->update(['latitude' => 51.53]);
    $this->sam->locations()->attach($stationRoad);
    makeShift($this->sam);
    makeShift($this->sam, '2026-12-30 09:00', '2026-12-30 17:00');
    clock('clock-in', $this->sam);

    $this->travelTo('2026-12-30 09:00');
    clock('clock-in', $this->sam, at: $stationRoad)->assertJsonPath('record.clocked_in', '09:00')->assertJsonPath('record.location', 'Station Road');
});

test('each location decides how early people can clock in', function () {
    $stationRoad = makeLocation('Station Road');
    $stationRoad->update(['latitude' => 51.53, 'earliest_clock_in_minutes' => 60]);
    $this->sam->locations()->attach($stationRoad);
    makeShift($this->sam, '2026-12-29 10:00');
    $early = makeShift($this->sam, '2026-12-29 10:00', changes: ['location_id' => $stationRoad->id]);

    $this->travelTo('2026-12-29 08:59');
    clock('clock-in', $this->sam, at: $stationRoad)->assertJsonValidationErrorFor('too_early');
    $this->travelTo('2026-12-29 09:00');
    clock('clock-in', $this->sam, at: $stationRoad)->assertOk();
    expect(AttendanceRecord::sole()->shift_id)->toBe($early->id);

    $priya = makeStaff('Priya Patel');
    makeShift($priya, '2026-12-29 10:00');
    clock('clock-in', $priya)->assertJsonPath('errors.too_early.0', 'You can clock in from 9:45am.');
});

test('home starts on the location of the next shift, and shows another when chosen', function () {
    $stationRoad = makeLocation('Station Road');
    $this->sam->locations()->attach($stationRoad);
    makeShift($this->sam, '2026-12-29 09:00');
    makeShift($this->sam, '2026-12-30 14:00', changes: ['location_id' => $stationRoad->id]);
    $home = fn (?int $id = null) => $this->actingAs($this->sam, 'staff')->getJson('/api/home'.($id ? "?location_id={$id}" : ''))->assertOk();

    $this->travelTo('2026-12-29 09:00');
    $home()->assertJsonPath('location_id', $this->location->id)->assertJsonPath('situation', 'ready');
    $home($stationRoad->id)->assertJsonPath('location_id', $stationRoad->id)->assertJsonPath('situation', 'no_shift')->assertJsonPath('shift.location', 'Station Road');

    // One that isn't theirs is ignored.
    $home(makeLocation('Elsewhere')->id)->assertJsonPath('location_id', $this->location->id);
});

test('someone who chooses a location clocks in there or not at all', function () {
    $stationRoad = makeLocation('Station Road');
    $stationRoad->update(['latitude' => 51.53]);
    $elsewhere = makeLocation('Elsewhere');
    $this->sam->locations()->attach($stationRoad);
    makeShift($this->sam, '2026-12-29 17:00');
    $this->travelTo('2026-12-29 09:00');

    // The evening shift is at the other location.
    clock('clock-in', $this->sam, changes: ['without_shift' => true], at: $stationRoad)->assertJsonValidationErrorFor('too_early');
    clock('clock-in', $this->sam, changes: ['without_shift' => true, 'location_id' => $this->location->id])->assertJsonValidationErrorFor('too_early');
    clock('clock-in', $this->sam, changes: ['without_shift' => true, 'location_id' => $stationRoad->id])->assertJsonValidationErrorFor('too_far');
    clock('clock-in', $this->sam, changes: ['without_shift' => true, 'location_id' => $elsewhere->id])->assertJsonValidationErrorFor('location_id');
    clock('clock-in', $this->sam, changes: ['without_shift' => true, 'location_id' => $stationRoad->id], at: $stationRoad)->assertJsonPath('record.location', 'Station Road');
});

test('choosing a location doesn’t avoid the early limit of a shift there', function () {
    $stationRoad = makeLocation('Station Road');
    $this->sam->locations()->attach($stationRoad);
    makeShift($this->sam, '2026-12-29 09:00');
    makeShift($this->sam, '2026-12-29 14:00', changes: ['location_id' => $stationRoad->id]);

    $this->travelTo('2026-12-29 09:00');
    clock('clock-in', $this->sam, changes: ['without_shift' => true, 'location_id' => $stationRoad->id])->assertJsonValidationErrorFor('too_early');
    clock('clock-in', $this->sam, changes: ['location_id' => $this->location->id])->assertJsonPath('record.location', $this->location->name);
});

test('a location can’t be deactivated during a shift nobody has clocked in to', function () {
    $this->travelTo('2026-12-29 11:00');
    $shift = makeShift($this->sam);
    $draft = makeShift($this->sam, '2026-12-29 10:00', '2026-12-29 12:00', ['published_at' => null]);
    $deactivate = fn () => $this->actingAs(User::factory()->create(), 'web')->patch(route('locations.status', $this->location), ['is_active' => false]);

    $deactivate()->assertSessionHasErrors(['is_active' => 'Move or remove these shifts first: Sam Shaw on Tue 29 Dec.']);
    expect($this->location->refresh()->is_active)->toBeTrue();

    $shift->delete();
    $deactivate()->assertSessionHasNoErrors();
    expect($this->location->refresh()->is_active)->toBeFalse()->and($draft->exists)->toBeTrue();
});

test('nobody can clock in to a shift at an inactive location', function () {
    makeShift($this->sam);
    $this->location->update(['is_active' => false]);

    $this->actingAs($this->sam, 'staff')->getJson('/api/home')->assertJsonPath('situation', 'no_shift');
    clock('clock-in', $this->sam)->assertJsonValidationErrors('no_shift');
    expect(AttendanceRecord::query()->count())->toBe(0);
});

test('someone can’t be taken off a location while clocked in there', function () {
    $station = makeLocation('Station Road');
    $priya = makeStaff('Priya Patel', [makePayType(), makePayType(location: $station)]);
    makeShift($priya, changes: ['location_id' => $station->id]);
    clock('clock-in', $priya, at: $station)->assertOk();
    $save = fn (array $locationIds) => $this->actingAs(User::factory()->create(), 'web')->put(route('staff.update', $priya), [
        'name' => 'Priya Patel', 'email' => $priya->email, 'start_date' => '2026-01-01', 'location_ids' => $locationIds,
    ]);
    $manager = User::factory()->manager($station)->create();
    $remove = fn () => $this->actingAs($manager, 'web')->delete(route('staff.remove-location', [$priya, $station]));
    $problem = 'Priya Patel is clocked in at Station Road. That record must be closed first.';

    $save([$this->location->id])->assertSessionHasErrors(['location_ids' => $problem]);
    $remove()->assertSessionHasErrors(['location' => $problem]);
    expect($priya->locations()->count())->toBe(2);

    // Only the location they are working at is held.
    $save([$station->id])->assertSessionHasNoErrors();
    $save([$this->location->id, $station->id])->assertSessionHasNoErrors();
    $this->travelTo('2026-12-29 17:00');
    clock('clock-out', $priya, at: $station)->assertOk();
    $remove()->assertSessionHasNoErrors();
    expect($priya->locations()->pluck('locations.id')->all())->toBe([$this->location->id]);
});
