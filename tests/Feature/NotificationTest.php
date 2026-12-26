<?php

use App\Enums\RequestType;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Rota\RotaService;
use App\Notifications\StaffAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo('2026-12-28 12:00');
    $this->actingAs(User::factory()->create());
});

/** @return list<string> the titles sent to one person */
function alertsFor(Staff $staff): array
{
    return Notification::sent($staff, StaffAlert::class)->map(fn (StaffAlert $alert) => $alert->title)->values()->all();
}

function shiftForm(Staff $staff, array $changes = []): array
{
    return ['staff_id' => $staff->id, 'location_id' => $staff->locations->first()->id, 'day' => '2026-12-30', 'start' => '09:00', 'end' => '17:00', 'planned_break_minutes' => 30, 'note' => null, ...$changes];
}

function publishWeek(Staff $staff): void
{
    app(RotaService::class)->publish($staff->locations->first(), CarbonImmutable::parse('2026-12-28'));
}

test('publishing tells each person with a new shift, once', function () {
    Notification::fake();
    [$sam, $priya, $alex] = [makeStaff(), makeStaff('Priya Patel'), makeStaff('Alex Ash')];
    $this->post(route('shifts.store'), shiftForm($sam))->assertSessionHasNoErrors();
    $this->post(route('shifts.store'), shiftForm($sam, ['day' => '2026-12-31']))->assertSessionHasNoErrors();
    $this->post(route('shifts.store'), shiftForm($priya))->assertSessionHasNoErrors();
    Notification::assertNothingSent();

    publishWeek($sam);
    expect(alertsFor($sam))->toBe(['Your rota is ready'])->and(alertsFor($priya))->toBe(['Your rota is ready'])->and(alertsFor($alex))->toBe([])
        ->and(Notification::sent($sam, StaffAlert::class)->first()->body)->toBe("2 new shifts at {$sam->locations->first()->name}, week of 28 Dec.");

    publishWeek($sam);
    expect(alertsFor($sam))->toHaveCount(1);
});

test('a change to a published shift tells only the person affected', function () {
    Notification::fake();
    [$sam, $priya] = [makeStaff(), makeStaff('Priya Patel')];
    publishWeek($sam);
    $this->post(route('shifts.store'), shiftForm($sam))->assertSessionHasNoErrors();
    $shift = $sam->hasMany(Shift::class)->firstOrFail();

    $this->put(route('shifts.update', $shift), shiftForm($sam))->assertSessionHasNoErrors();
    expect(alertsFor($sam))->toBe(['New shift']);

    $this->put(route('shifts.update', $shift), shiftForm($sam, ['start' => '10:00']))->assertSessionHasNoErrors();
    expect(alertsFor($sam))->toBe(['New shift', 'Shift changed'])->and(alertsFor($priya))->toBe([]);

    $this->put(route('shifts.update', $shift), shiftForm($priya, ['start' => '10:00']))->assertSessionHasNoErrors();
    expect(alertsFor($sam))->toBe(['New shift', 'Shift changed', 'Shift removed'])->and(alertsFor($priya))->toBe(['New shift']);

    $this->delete(route('shifts.destroy', $shift))->assertSessionHasNoErrors();
    expect(alertsFor($priya))->toBe(['New shift', 'Shift removed'])->and(alertsFor($sam))->toHaveCount(3);
});

test('moving a published shift to an unpublished week tells the person it was removed', function () {
    Notification::fake();
    $sam = makeStaff();
    publishWeek($sam);
    $shift = makeShift($sam, '2026-12-30 09:00', '2026-12-30 17:00');

    $this->put(route('shifts.update', $shift), shiftForm($sam, ['day' => '2027-01-06']))->assertSessionHasNoErrors();
    expect(alertsFor($sam))->toBe(['Shift removed'])
        ->and(Notification::sent($sam, StaffAlert::class)->first()->body)->toContain('Wed 30 Dec');
});

test('a shift reminder is sent once, an hour before', function () {
    Notification::fake();
    $sam = makeStaff();
    makeShift($sam, '2026-12-29 09:00', '2026-12-29 17:00');
    makeShift($sam, '2026-12-29 09:00', '2026-12-29 17:00', ['published_at' => null]);

    $this->travelTo('2026-12-29 07:59');
    $this->artisan('reminders:send');
    expect(alertsFor($sam))->toBe([]);

    $this->travelTo('2026-12-29 08:00');
    $this->artisan('reminders:send');
    $this->artisan('reminders:send');
    expect(alertsFor($sam))->toBe(['Your shift starts at 9:00am']);
});

test('there is no shift reminder for someone already clocked in, or just told about the shift', function () {
    Notification::fake();
    [$sam, $priya] = [makeStaff(), makeStaff('Priya Patel')];
    publishWeek($sam);
    makeRecord(makeShift($sam, '2026-12-29 09:00', '2026-12-29 17:00'), '2026-12-29 08:50', null);
    $this->travelTo('2026-12-29 08:55');
    $this->post(route('shifts.store'), shiftForm($priya, ['day' => '2026-12-29', 'start' => '09:30']))->assertSessionHasNoErrors();

    $this->artisan('reminders:send');
    expect(alertsFor($sam))->toBe([])->and(alertsFor($priya))->toBe(['New shift']);
});

test('a missing clock-out reminder is sent once, 15 minutes after the planned finish', function () {
    Notification::fake();
    [$sam, $priya] = [makeStaff(), makeStaff('Priya Patel')];
    makeRecord(makeShift($sam, '2026-12-29 22:00', '2026-12-30 06:00'), '2026-12-29 22:00', null);
    makeRecord(makeShift($priya, '2026-12-29 22:00', '2026-12-30 06:00'), '2026-12-29 22:00', '2026-12-30 06:00');

    $this->travelTo('2026-12-30 06:14');
    $this->artisan('reminders:send');
    expect(alertsFor($sam))->toBe([]);

    $this->travelTo('2026-12-30 06:15');
    $this->artisan('reminders:send');
    $this->artisan('reminders:send');
    expect(alertsFor($sam))->toBe(['Did you forget to clock out?'])->and(alertsFor($priya))->toBe([]);
});

test('an answered request sends one notification, even when it changes the record', function () {
    Notification::fake();
    $sam = makeStaff();
    $this->travelTo('2026-12-30 12:00');
    $record = makeRecord(makeShift($sam), '2026-12-29 09:30', '2026-12-29 17:00');
    $request = StaffRequest::query()->create(['staff_id' => $sam->id, 'attendance_record_id' => $record->id, 'type' => RequestType::ForgotClockIn, 'day' => '2026-12-29', 'time' => '09:00', 'message' => null]);

    $this->put(route('requests.update', $request), ['decision' => 'accept', 'time' => '09:00'])->assertSessionHasNoErrors();
    expect(alertsFor($sam))->toBe(['Your request was answered'])
        ->and(Notification::sent($sam, StaffAlert::class)->first()->body)->toBe('Forgot to clock in, Tue 29 Dec: accepted.');
});

test('the owner correcting a record tells the person', function () {
    Notification::fake();
    $sam = makeStaff();
    $this->travelTo('2026-12-30 12:00');
    $record = makeRecord(makeShift($sam), '2026-12-29 09:30', '2026-12-29 17:00');

    $this->put(route('records.update', $record), ['clocked_in' => '2026-12-29T09:00', 'clocked_out' => '2026-12-29T17:00', 'breaks' => [], 'reason' => 'Wrong start'])->assertSessionHasNoErrors();
    expect(alertsFor($sam))->toBe(['Your hours were changed']);
});

test('notifications go to signed-in phones, and stop after signing out or removing the app', function () {
    Http::fake(['exp.host/*' => Http::sequence()
        ->push(['data' => [['status' => 'ok', 'id' => 'a'], ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]])
        ->push(['data' => [['status' => 'ok', 'id' => 'b']]])]);
    [$sam, $priya] = [makeStaff(), makeStaff('Priya Patel')];
    $save = function (Staff $staff, string $phone) {
        $token = $staff->createToken($phone)->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($token)->postJson('/api/push-token', ['push_token' => "ExponentPushToken[{$phone}]"])->assertNoContent();

        return $token;
    };
    $first = $save($sam, 'one');
    $save($sam, 'two');
    $save($sam, 'shared');
    $save($priya, 'shared');

    $sam->notify(new StaffAlert('Title', 'Body', 'rota'));
    Http::assertSent(fn ($request) => collect($request->data())->pluck('to')->all() === ['ExponentPushToken[one]', 'ExponentPushToken[two]']
        && $request[0]['data'] === ['screen' => 'rota']);

    $sam->notify(new StaffAlert('Title', 'Body', 'rota'));
    Http::assertSent(fn ($request) => count($request->data()) === 1);

    auth()->forgetGuards();
    $this->withToken($first)->postJson('/api/logout')->assertNoContent();
    $sam->notify(new StaffAlert('Title', 'Body', 'rota'));
    Http::assertSentCount(2);
});

test('only a staff login can save a push token, and it must be a real one', function () {
    $this->postJson('/api/push-token', ['push_token' => 'ExponentPushToken[x]'])->assertUnauthorized();
    $token = makeStaff()->createToken('phone')->plainTextToken;
    auth()->forgetGuards();
    $this->withToken($token)->postJson('/api/push-token', ['push_token' => 'https://example.com'])->assertUnprocessable();
});
