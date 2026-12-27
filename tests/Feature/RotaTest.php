<?php

use App\Enums\PayKind;
use App\Models\ChangeLog;
use App\Models\OffDay;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Rota\RotaService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00');
    $this->actingAs(User::factory()->create());
});

function shiftInput(Staff $staff, array $changes = []): array
{
    return [
        'staff_id' => $staff->id,
        'location_id' => $staff->locations->first()->id,
        'day' => '2026-12-29',
        'start' => '09:00',
        'end' => '17:00',
        'planned_break_minutes' => 30,
        'note' => null,
        ...$changes,
    ];
}

test('guests cannot open the rota', function () {
    auth()->logout();
    $this->get(route('rota.index'))->assertRedirect(route('login'));
});

test('the owner can add, edit and remove a shift', function () {
    $staff = makeStaff();

    $this->post(route('shifts.store'), shiftInput($staff, ['note' => 'Open up']))->assertSessionHasNoErrors();
    $shift = Shift::sole();
    expect($shift->starts_at->format('Y-m-d H:i'))->toBe('2026-12-29 09:00')
        ->and($shift->isOvernight())->toBeFalse()
        ->and($shift->note)->toBe('Open up');

    $this->put(route('shifts.update', $shift), shiftInput($staff, ['end' => '15:00']))->assertSessionHasNoErrors();
    expect($shift->refresh()->lengthMinutes())->toBe(360);

    $this->delete(route('shifts.destroy', $shift));
    expect(Shift::count())->toBe(0);
});

test('a night shift ends the next day and belongs to the day it starts', function () {
    $staff = makeStaff();
    $this->post(route('shifts.store'), shiftInput($staff, ['day' => '2027-01-03', 'start' => '22:00', 'end' => '06:00']));

    $shift = Shift::sole();
    expect($shift->isOvernight())->toBeTrue()
        ->and($shift->day->toDateString())->toBe('2027-01-03')
        ->and($shift->ends_at->format('Y-m-d H:i'))->toBe('2027-01-04 06:00');

    $this->get(route('rota.index', ['date' => '2026-12-28']))->assertInertia(fn (Assert $page) => $page
        ->has('shifts', 1)
        ->where('shifts.0.is_overnight', true)
        ->where('staff.0.planned_minutes', 450));
    $this->get(route('rota.index', ['date' => '2027-01-04']))->assertInertia(fn (Assert $page) => $page->has('shifts', 0));
});

test('a night shift counts the time that really passes when the clocks change', function (string $day, int $hours, string $savedStart) {
    $staff = makeStaff();
    $this->post(route('shifts.store'), shiftInput($staff, ['day' => $day, 'start' => '22:00', 'end' => '06:00']));

    expect(Shift::sole()->lengthMinutes())->toBe($hours * 60)
        ->and(DB::table('shifts')->value('starts_at'))->toBe($savedStart);
})->with([
    'clocks go forward' => ['2027-03-27', 7, '2027-03-27 22:00:00'],
    'clocks go back' => ['2027-10-30', 9, '2027-10-30 21:00:00'],
    'ordinary night' => ['2027-01-10', 8, '2027-01-10 22:00:00'],
]);

test('shifts that are not allowed are refused', function (array $changes, string $field) {
    $staff = makeStaff();
    makeLocation('Not assigned');
    OffDay::create(['staff_id' => $staff->id, 'day' => '2026-12-31']);

    $this->post(route('shifts.store'), shiftInput($staff, $changes))->assertSessionHasErrors($field);
    expect(Shift::count())->toBe(0);
})->with([
    'end equal to start' => [['end' => '09:00'], 'end'],
    'location not assigned' => [['location_id' => 2], 'staff_id'],
    'day marked Off' => [['day' => '2026-12-31'], 'staff_id'],
    'break as long as the shift' => [['end' => '09:30'], 'planned_break_minutes'],
]);

test('inactive staff cannot be given a shift', function () {
    $staff = makeStaff();
    $staff->update(['is_active' => false]);

    $this->post(route('shifts.store'), shiftInput($staff))->assertSessionHasErrors('staff_id');
});

test('overlapping shifts at two locations show a warning and can be saved anyway', function () {
    $staff = makeStaff('Sam Shaw', location: makeLocation('High Street'));
    $station = makeLocation('Station Road');
    $staff->locations()->attach($station);
    $this->post(route('shifts.store'), shiftInput($staff));
    $overlap = shiftInput($staff, ['location_id' => $station->id, 'start' => '16:00', 'end' => '20:00']);

    $this->post(route('shifts.store'), $overlap)
        ->assertSessionHasErrors(['overlap' => 'Sam Shaw already works 09:00 to 17:00 on Tue 29 Dec at High Street.']);
    expect(Shift::count())->toBe(1);

    $this->post(route('shifts.store'), [...$overlap, 'allow_overlap' => true])->assertSessionHasNoErrors();
    expect(Shift::count())->toBe(2);
});

test('a night shift overlaps the next morning, but back-to-back shifts do not', function () {
    $staff = makeStaff();
    $this->post(route('shifts.store'), shiftInput($staff, ['start' => '22:00', 'end' => '06:00']));

    $this->post(route('shifts.store'), shiftInput($staff, ['day' => '2026-12-30', 'start' => '05:00', 'end' => '12:00']))->assertSessionHasErrors('overlap');
    $this->post(route('shifts.store'), shiftInput($staff, ['day' => '2026-12-30', 'start' => '06:00', 'end' => '12:00']))->assertSessionHasNoErrors();
});

test('editing a shift does not overlap with itself', function () {
    $staff = makeStaff();
    $this->post(route('shifts.store'), shiftInput($staff));

    $this->put(route('shifts.update', Shift::sole()), shiftInput($staff, ['start' => '10:00']))->assertSessionHasNoErrors();
});

test('a day can be marked Off and cleared, but not while it has a shift', function () {
    $staff = makeStaff();
    $off = ['staff_id' => $staff->id, 'day' => '2026-12-29', 'is_off' => true];

    $this->put(route('rota.off'), $off)->assertSessionHasNoErrors();
    $this->put(route('rota.off'), $off)->assertSessionHasNoErrors();
    expect(OffDay::count())->toBe(1);
    $this->get(route('rota.index'))->assertInertia(fn (Assert $page) => $page->where('staff.0.off_days', ['2026-12-29']));

    $this->put(route('rota.off'), [...$off, 'is_off' => false]);
    expect(OffDay::count())->toBe(0);

    $this->post(route('shifts.store'), shiftInput($staff));
    $this->put(route('rota.off'), $off)->assertSessionHasErrors('off');
});

test('copy last week skips inactive staff, Off days and overlaps, and lists them', function () {
    $sam = makeStaff('Sam Shaw');
    $priya = makeStaff('Priya Patel');
    $lee = makeStaff('Lee Long');
    $rota = app(RotaService::class);

    foreach ([[$sam, '2026-12-21'], [$sam, '2026-12-22'], [$sam, '2026-12-23'], [$priya, '2026-12-21'], [$lee, '2026-12-21']] as [$person, $day]) {
        $rota->saveShift(shiftInput($person, ['day' => $day]), false);
    }
    $priya->update(['is_active' => false]);
    OffDay::create(['staff_id' => $sam->id, 'day' => '2026-12-29']);
    $rota->saveShift(shiftInput($sam, ['day' => '2026-12-30', 'start' => '12:00', 'end' => '20:00']), false);

    $this->post(route('rota.copy'), ['week' => '2026-12-28', 'location_id' => null])
        ->assertInertiaFlash('copyResult', [
            'copied' => 2,
            'skipped' => [
                'Mon 28 Dec, 09:00 to 17:00: Priya Patel is inactive.',
                'Tue 29 Dec, 09:00 to 17:00: Sam Shaw is marked Off that day.',
                'Wed 30 Dec, 09:00 to 17:00: Sam Shaw already has a shift at that time.',
            ],
        ]);

    $this->post(route('rota.copy'), ['week' => '2026-12-28', 'location_id' => null]);
    expect(Shift::whereDate('day', '2026-12-28')->count())->toBe(2);
});

test('copied shifts keep their local time when the clocks change', function () {
    $staff = makeStaff();
    app(RotaService::class)->saveShift(shiftInput($staff, ['day' => '2027-03-23']), false);

    $this->post(route('rota.copy'), ['week' => '2027-03-29']);
    expect(Shift::latest('id')->first()->starts_at->format('Y-m-d H:i'))->toBe('2027-03-30 09:00');
});

test('planned hours cover every location and take off only unpaid breaks', function () {
    $staff = makeStaff('Sam Shaw', makePayType(paidBreakMinutes: 20), makeLocation('High Street'));
    $station = makeLocation('Station Road');
    $staff->locations()->attach($station);
    $this->post(route('shifts.store'), shiftInput($staff));
    $this->post(route('shifts.store'), shiftInput($staff, ['day' => '2026-12-30', 'location_id' => $station->id]));

    $this->get(route('rota.index', ['location' => $station->id]))->assertInertia(fn (Assert $page) => $page
        ->has('shifts', 1)
        ->where('staff.0.planned_minutes', 2 * (480 - 10)));
});

test('a location with future shifts cannot be deactivated', function () {
    $staff = makeStaff('Sam Shaw');
    $location = $staff->locations->first();
    $this->post(route('shifts.store'), shiftInput($staff));

    $this->patch(route('locations.status', $location), ['is_active' => '0'])
        ->assertSessionHasErrors(['is_active' => 'Move or remove these future shifts first: Sam Shaw on Tue 29 Dec.']);
    expect($location->refresh()->is_active)->toBeTrue();
});

test('deactivating someone removes future shifts and keeps past ones', function () {
    $staff = makeStaff();
    $this->post(route('shifts.store'), shiftInput($staff, ['day' => '2026-12-21']));
    $this->post(route('shifts.store'), shiftInput($staff));

    $this->get(route('staff.edit', $staff))->assertInertia(fn (Assert $page) => $page->has('staff.future_shifts', 1));
    $this->patch(route('staff.status', $staff), ['is_active' => '0']);

    expect(Shift::sole()->day->toDateString())->toBe('2026-12-21');
});

test('a location cannot be taken off someone with future shifts there', function () {
    $staff = makeStaff();
    $this->post(route('shifts.store'), shiftInput($staff));

    $this->put(route('staff.update', $staff), [
        'name' => $staff->name, 'email' => $staff->email, 'start_date' => '2026-01-01', 'location_ids' => [makeLocation('Other')->id],
    ])->assertSessionHasErrors('location_ids');
});

test('staff see a shift only after its week is published for its location', function () {
    $highStreet = makeLocation();
    $stationRoad = makeLocation('Station Road');
    $sam = makeStaff(location: $highStreet);
    $sam->locations()->attach($stationRoad);
    $priya = makeStaff('Priya Patel', location: $highStreet);
    $this->post(route('shifts.store'), shiftInput($sam, ['location_id' => $highStreet->id, 'start' => '22:00', 'end' => '06:00', 'note' => 'Lock up']));
    $this->post(route('shifts.store'), shiftInput($sam, ['location_id' => $stationRoad->id, 'day' => '2026-12-30']));
    $this->put(route('rota.off'), ['staff_id' => $sam->id, 'day' => '2027-01-01', 'is_off' => true]);
    $calendar = fn (Staff $staff) => $this->actingAs($staff, 'staff')->getJson('/api/rota')->assertOk()->json('weeks');

    $week = $calendar($sam)[0];
    expect($week['is_published'])->toBeFalse()
        ->and($week['unpublished_locations'])->toBe(['High Street', 'Station Road'])
        ->and(collect($week['days'])->pluck('shifts')->flatten(1))->toBeEmpty()
        ->and(collect($week['days'])->where('is_off', true))->toBeEmpty();

    $this->post(route('rota.publish'), ['week' => '2026-12-28', 'location_id' => $highStreet->id])->assertSessionHasNoErrors();

    $weeks = $calendar($sam);
    expect($weeks)->toHaveCount(4)
        ->and($weeks[0]['is_published'])->toBeTrue()
        ->and($weeks[0]['unpublished_locations'])->toBe(['Station Road'])
        ->and($weeks[0]['days'][1]['shifts'][0])->toMatchArray(['start' => '22:00', 'end' => '06:00', 'is_overnight' => true, 'location' => 'High Street', 'note' => 'Lock up'])
        ->and($weeks[0]['days'][2]['shifts'])->toBe([])
        ->and($weeks[0]['days'][4]['is_off'])->toBeTrue()
        ->and($weeks[1]['is_published'])->toBeFalse();

    // Someone else at the same location sees empty days, not Sam's shift.
    $week = $calendar($priya)[0];
    expect($week['is_published'])->toBeTrue()
        ->and(collect($week['days'])->pluck('shifts')->flatten(1))->toBeEmpty();
});

test('changes to a published week are visible straight away', function () {
    $staff = makeStaff();
    $locationId = $staff->locations->first()->id;
    $this->post(route('rota.publish'), ['week' => '2026-12-28', 'location_id' => $locationId]);

    $this->post(route('shifts.store'), shiftInput($staff));
    $shift = Shift::sole();
    expect($shift->published_at)->not->toBeNull();

    $this->put(route('shifts.update', $shift), shiftInput($staff, ['start' => '10:00']));
    $this->actingAs($staff, 'staff')->getJson('/api/rota')->assertJsonPath('weeks.0.days.1.shifts.0.start', '10:00');

    // The next week isn't published, so moving the shift there hides it.
    $this->put(route('shifts.update', $shift), shiftInput($staff, ['day' => '2027-01-05']));
    expect($shift->refresh()->published_at)->toBeNull();
});

test('copied shifts stay drafts in a published week until it is published again', function () {
    $staff = makeStaff();
    $locationId = $staff->locations->first()->id;
    $this->post(route('shifts.store'), shiftInput($staff, ['day' => '2026-12-22']));
    $this->post(route('rota.publish'), ['week' => '2026-12-28', 'location_id' => $locationId]);
    $this->post(route('rota.copy'), ['week' => '2026-12-28']);
    $copy = Shift::query()->latest('id')->first();

    $this->put(route('shifts.update', $copy), shiftInput($staff, ['end' => '16:00']));
    expect($copy->refresh()->published_at)->toBeNull();
    $this->get(route('rota.index'))->assertInertia(fn (Assert $page) => $page
        ->where('locations.0.is_published', true)->where('locations.0.draft_count', 1)->where('shifts.0.is_draft', true));

    $this->post(route('rota.publish'), ['week' => '2026-12-28', 'location_id' => $locationId]);
    expect($copy->refresh()->published_at)->not->toBeNull();
});

test('an owner session cannot open the staff app calendar', function () {
    $this->getJson('/api/rota')->assertUnauthorized();
});

test('the day view has that day and night shifts still running from the day before', function () {
    $sam = makeStaff('Sam Shaw');
    $jordan = makeStaff('Jordan Lee');
    $day = makeShift($sam, '2026-12-29 09:00', '2026-12-29 17:00');
    $night = makeShift($jordan, '2026-12-28 22:00', '2026-12-29 06:00');
    makeShift($sam, '2026-12-28 09:00', '2026-12-28 17:00');
    makeShift($sam, '2026-12-30 09:00', '2026-12-30 17:00');

    $this->get(route('rota.index', ['view' => 'day', 'date' => '2026-12-29']))->assertInertia(fn (Assert $page) => $page
        ->where('period.previous', '2026-12-28')
        ->where('period.next', '2026-12-30')
        ->where('shifts', fn ($shifts) => $shifts->pluck('id')->all() === [$night->id, $day->id])
        // The night shift's hours belong to the day before.
        ->where('staff', fn ($staff) => $staff->pluck('planned_minutes', 'name')->all() === ['Jordan Lee' => 0, 'Sam Shaw' => 450]));
});

test('the person view has one person’s whole weeks for a month, at every location', function () {
    $high = makeLocation('High Street');
    $sam = makeStaff('Sam Shaw', makePayType(PayKind::SalaryOvertime), $high);
    $sam->locations()->attach($station = makeLocation('Station Road'));
    makeShift($sam, '2026-12-01 09:00', '2026-12-01 17:00');
    makeShift($sam, '2027-01-03 09:00', '2027-01-03 17:00', ['location_id' => $station->id]);
    makeShift($sam, '2027-01-04 09:00', '2027-01-04 17:00');
    makeShift(makeStaff('Priya Patel'), '2026-12-02 09:00', '2026-12-02 17:00');

    $this->get(route('rota.index', ['view' => 'person', 'staff' => $sam->id, 'date' => '2026-12-29', 'location' => $high->id]))->assertInertia(fn (Assert $page) => $page
        ->where('staffId', $sam->id)
        ->where('period.previous', '2026-11-01')
        ->where('period.next', '2027-01-01')
        ->has('weeks', 5)
        ->where('weeks.0.starts_on', '2026-11-30')
        ->where('weeks.0.planned_minutes', 450)
        ->where('weeks.0.contracted_minutes', 2400)
        ->where('weeks.4.planned_minutes', 450)
        ->has('shifts', 2)
        // Everyone is listed, to choose someone else.
        ->has('staff', 2));

    // Without a choice, the first person by name.
    $this->get(route('rota.index', ['view' => 'person']))->assertInertia(fn (Assert $page) => $page->where('staffId', Staff::firstWhere('name', 'Priya Patel')->id));
});

/** @return list<string> oldest first */
function rotaHistory(int $locationId): array
{
    return ChangeLog::query()->where('location_id', $locationId)->orderBy('id')->pluck('action')->all();
}

test('every rota change is in its location’s history', function () {
    $staff = makeStaff();
    $locationId = $staff->locations->first()->id;

    $this->post(route('shifts.store'), shiftInput($staff));
    $shift = Shift::sole();
    $this->put(route('shifts.update', $shift), shiftInput($staff));
    $this->put(route('shifts.update', $shift), shiftInput($staff, ['start' => '10:00']));
    $this->post(route('rota.publish'), ['week' => '2026-12-28', 'location_id' => $locationId]);
    $this->post(route('rota.copy'), ['week' => '2027-01-04']);
    $this->delete(route('shifts.destroy', $shift));

    expect(rotaHistory($locationId))->toBe(['shift added', 'shift changed', 'rota published', 'last week copied', 'shift removed']);
    $change = ChangeLog::query()->firstWhere('action', 'shift changed');
    expect($change->user_id)->toBe(User::sole()->id)
        ->and($change->old_values['times'])->toBe('9:00am to 5:00pm')
        ->and($change->new_values['times'])->toBe('10:00am to 5:00pm');
});

test('a shift moved to another location is in both histories', function () {
    $staff = makeStaff();
    $from = $staff->locations->first();
    $to = makeLocation('Station Road');
    $staff->locations()->attach($to);
    $this->post(route('shifts.store'), shiftInput($staff));

    $this->put(route('shifts.update', Shift::sole()), shiftInput($staff, ['location_id' => $to->id]))->assertSessionHasNoErrors();

    expect(rotaHistory($from->id))->toBe(['shift added', 'shift removed'])->and(rotaHistory($to->id))->toBe(['shift added']);
});
