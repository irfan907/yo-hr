<?php

use App\Models\AttendancePhoto;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Attendance\KioskService;
use App\Modules\Staff\StaffLoginService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-29 09:00');
});

function givePin(Staff $staff): string
{
    return app(StaffLoginService::class)->createPin($staff);
}

/** Use the tablet at a location, with nobody signed in. */
function kiosk(string $pin, ?string $action = null, array $changes = [], ?Location $at = null): TestResponse
{
    static $tokens = [];
    $location = $at ?? Location::query()->firstOrFail();
    $token = Kiosk::query()->where('location_id', $location->id)->exists()
        ? $tokens[$location->id]
        : $tokens[$location->id] = app(KioskService::class)->setUp($location);

    return test()->withCookie('kiosk', $token)->post($action ? '/kiosk/clock' : '/kiosk/pin', [
        'pin' => $pin,
        ...($action ? ['action' => $action, 'photo' => UploadedFile::fake()->image('photo.jpg')] : []),
        ...$changes,
    ], ['Accept' => 'application/json']);
}

test('the owner turns a tablet into a kiosk, which signs them out', function () {
    $location = makeLocation();
    $response = $this->actingAs(User::factory()->create())->post(route('kiosk.store', $location))->assertRedirect(route('kiosk.show'));

    $this->assertGuest('web');
    $this->withCookie('kiosk', $response->getCookie('kiosk')->getValue())->get(route('kiosk.show'))
        ->assertInertia(fn ($page) => $page->component('kiosk')->where('location', $location->name));
    $this->get(route('home'))->assertRedirect(route('login'));
});

test('only the owner can set up or remove kiosks and see photos', function () {
    $sam = makeStaff();
    kiosk(givePin($sam), 'clock_in', ['without_shift' => '1'])->assertOk();

    $this->post(route('kiosk.store', Location::sole()))->assertRedirect(route('login'));
    $this->delete(route('kiosk.destroy', Kiosk::sole()))->assertRedirect(route('login'));
    $this->get(route('attendance-photos.show', AttendancePhoto::sole()))->assertRedirect(route('login'));
    $this->post(route('staff.pin.store', $sam))->assertRedirect(route('login'));
    $this->post(route('pay.finalise'))->assertRedirect(route('login'));
});

test('a person clocks in, takes a break and clocks out, with a photo each time', function () {
    $sam = makeStaff();
    makeShift($sam);
    $pin = givePin($sam);

    kiosk($pin)->assertOk()->assertJson(['name' => 'Sam Shaw', 'situation' => 'ready']);
    expect(AttendancePhoto::query()->count())->toBe(0);

    kiosk($pin, 'clock_in')->assertOk()->assertJson(['situation' => 'working']);
    $this->travelTo('2026-12-29 12:00');
    kiosk($pin, 'start_break')->assertJson(['situation' => 'on_break']);
    $this->travelTo('2026-12-29 12:30');
    kiosk($pin, 'end_break')->assertJson(['situation' => 'working']);
    $this->travelTo('2026-12-29 17:00');
    kiosk($pin, 'clock_out')->assertJson(['situation' => 'finished']);

    $record = AttendanceRecord::sole();
    expect($record->clocked_in_at->format('H:i'))->toBe('09:00')
        ->and($record->clocked_out_at->format('H:i'))->toBe('17:00')
        ->and($record->breakMinutes())->toBe(30)
        ->and($record->is_clock_in_provisional)->toBeFalse()
        ->and($record->photos->pluck('action.value')->all())->toBe(['clock_in', 'start_break', 'end_break', 'clock_out']);
    $record->photos->each(fn ($photo) => Storage::disk('local')->assertExists($photo->path));

    $this->actingAs(User::factory()->create())->get(route('records.show', $record))->assertInertia(fn ($page) => $page->has('photos', 4)->where('photos.0.label', 'Clock-in'));
    $this->get(route('attendance-photos.show', $record->photos->first()))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

test('the usual clocking rules apply on a kiosk', function () {
    $sam = makeStaff();
    $pin = givePin($sam);
    makeShift($sam, '2026-12-29 10:00', '2026-12-29 17:00');
    kiosk($pin, 'clock_in')->assertUnprocessable()->assertJsonValidationErrors('too_early');

    $elsewhere = makeLocation('Far Street');
    $elsewhere->update(['latitude' => 52.0]);
    $this->travelTo('2026-12-29 10:00');
    kiosk($pin, 'clock_in', at: $elsewhere)->assertUnprocessable()->assertJsonValidationErrors('too_far');
    expect(AttendancePhoto::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('a photo is needed, and a double tap makes one record and one photo', function () {
    $sam = makeStaff();
    makeShift($sam);
    $pin = givePin($sam);
    kiosk($pin, 'clock_in', ['photo' => ''])->assertJsonValidationErrors('photo');
    kiosk($pin, 'clock_in', ['photo' => UploadedFile::fake()->create('page.html', 1, 'text/html')])->assertJsonValidationErrors('photo');
    expect(AttendanceRecord::query()->count())->toBe(0);

    kiosk($pin, 'clock_in')->assertOk();
    kiosk($pin, 'clock_in')->assertOk();
    expect(AttendanceRecord::query()->count())->toBe(1)->and(AttendancePhoto::query()->count())->toBe(1);
});

test('only people with a current PIN can use a kiosk', function () {
    $this->actingAs(User::factory()->create());
    $sam = makeStaff();
    $this->post(route('staff.pin.store', $sam))->assertRedirect();
    $old = givePin($sam);
    $new = givePin($sam);
    kiosk($old)->assertJsonValidationErrors('pin');
    kiosk($new)->assertOk();

    $this->delete(route('staff.pin.destroy', $sam))->assertRedirect();
    kiosk($new)->assertJsonValidationErrors('pin');

    $last = givePin($sam);
    $this->patch(route('staff.status', $sam), ['is_active' => false])->assertSessionHasNoErrors();
    kiosk($last)->assertJsonValidationErrors('pin');
    expect($sam->refresh()->kiosk_pin_hash)->toBeNull();
});

test('too many wrong PINs lock the kiosk for five minutes', function () {
    $pin = givePin(makeStaff());
    $wrong = $pin === '000000' ? '000001' : '000000';

    foreach (range(1, 10) as $try) {
        kiosk($wrong)->assertJsonValidationErrors('pin');
    }

    kiosk($pin)->assertUnprocessable();
    $this->travel(6)->minutes();
    kiosk($pin)->assertOk();
});

test('a PIN is no use on a device that is not a kiosk, or was removed', function () {
    $pin = givePin(makeStaff());
    $this->postJson('/kiosk/pin', ['pin' => $pin])->assertForbidden();

    kiosk($pin)->assertOk();
    $token = app(KioskService::class)->setUp(Location::sole());
    $this->actingAs(User::factory()->create())->delete(route('kiosk.destroy', Kiosk::query()->latest('id')->first()));
    $this->withCookie('kiosk', $token)->postJson('/kiosk/pin', ['pin' => $pin])->assertForbidden();
});

test('finalising payroll deletes that period’s photos and nothing else', function () {
    $this->actingAs(User::factory()->create());
    $sam = makeStaff();
    $pin = givePin($sam);
    makeShift($sam);
    kiosk($pin, 'clock_in');
    $this->travelTo('2026-12-29 17:00');
    kiosk($pin, 'clock_out');
    $this->travelTo('2027-01-05 09:00');
    kiosk($pin, 'clock_in', ['without_shift' => '1'])->assertOk();
    [$december, $january] = AttendanceRecord::query()->orderBy('id')->get()->all();
    $finalise = fn () => $this->post(route('pay.finalise'), ['period' => 'month', 'date' => '2026-12-01']);

    // Not until everything in it is approved.
    $finalise()->assertSessionHasErrors('finalise');
    expect(AttendancePhoto::query()->count())->toBe(3);

    $this->put(route('records.approve', $december))->assertSessionHasNoErrors();
    $finalise()->assertSessionHasNoErrors();

    expect($december->photos()->count())->toBe(0)
        ->and($january->photos()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([$january->photos->first()->path])
        ->and($december->refresh()->clocked_out_at->format('H:i'))->toBe('17:00')
        ->and(ChangeLog::query()->firstWhere('action', 'payroll finalised')->new_values)->toBe(['photos_deleted' => 2]);
    $this->get(route('pay.index', ['period' => 'month', 'date' => '2026-12-01']))->assertInertia(fn ($page) => $page->where('finalised_on', '2027-01-05'));
});

test('payroll cannot be finalised before the period is over', function () {
    $this->actingAs(User::factory()->create())->post(route('pay.finalise'), ['period' => 'month', 'date' => '2026-12-01'])->assertSessionHasErrors('finalise');
});

test('photos are deleted after 90 days even if payroll is never finalised', function () {
    $sam = makeStaff();
    $pin = givePin($sam);
    kiosk($pin, 'clock_in', ['without_shift' => '1'])->assertOk();
    $this->travel(1)->days();
    kiosk($pin, 'clock_out')->assertOk();

    $this->travelTo('2027-03-29 09:00');
    $this->artisan('photos:delete-old');
    expect(AttendancePhoto::query()->count())->toBe(2);

    $this->travel(12)->hours();
    $this->artisan('photos:delete-old');
    expect(AttendancePhoto::query()->pluck('action')->map->value->all())->toBe(['clock_out'])
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and(AttendanceRecord::sole()->clocked_out_at)->not->toBeNull();
});
