<?php

use App\Enums\ClockMethod;
use App\Models\AttendancePhoto;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Staff\StaffLoginService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-29 09:00');
});

function givePin(Staff $staff): string
{
    return app(StaffLoginService::class)->createPin($staff);
}

/** Sign in to the app on a tablet, as someone who can turn on kiosk mode there. */
function signInTablet(Location $location): Staff
{
    $account = makeStaff("Morgan Miles {$location->name}", location: $location);
    app(StaffLoginService::class)->setKioskMode($account, true);
    givePin($account);

    return $account->withAccessToken($account->createToken('Tablet')->accessToken);
}

/** What the tablet sends, signed in as the person who turned kiosk mode on. */
function tablet(Staff $account, string $path, array $fields = []): TestResponse
{
    return test()->actingAs($account, 'staff')->post("/api/kiosk/{$path}", $fields, ['Accept' => 'application/json']);
}

/** Use the tablet at a location, turning on kiosk mode the first time. */
function kiosk(string $pin, ?string $action = null, array $changes = [], ?Location $at = null): TestResponse
{
    $location = $at ?? Location::query()->firstOrFail();
    $kiosk = Kiosk::query()->firstWhere('location_id', $location->id);

    if ($kiosk) {
        $login = PersonalAccessToken::query()->findOrFail($kiosk->personal_access_token_id);
        $account = $login->tokenable->withAccessToken($login);
    } else {
        tablet($account = signInTablet($location), 'on', ['location_id' => $location->id])->assertOk()->assertJson(['location' => $location->name]);
    }

    return tablet($account, $action ? 'clock' : 'pin', [
        'pin' => $pin,
        ...($action ? ['action' => $action, 'photo' => base64_encode(UploadedFile::fake()->image('photo.jpg')->getContent())] : []),
        ...$changes,
    ]);
}

test('someone with permission turns kiosk mode on, and only their PIN turns it off', function () {
    $location = makeLocation();
    $account = signInTablet($location);
    $account->currentAccessToken()->forceFill(['push_token' => 'ExponentPushToken[a]'])->save();
    $samsPin = givePin(makeStaff());
    $this->actingAs($account, 'staff')->getJson('/api/kiosk')->assertExactJson(['can_use' => true, 'needs_photo' => true, 'locations' => [['id' => $location->id, 'name' => $location->name, 'needs_photo' => true]]]);

    tablet($account, 'on', ['location_id' => $location->id])->assertOk()->assertExactJson(['location' => $location->name]);
    expect(Kiosk::sole()->location_id)->toBe($location->id)->and($account->currentAccessToken()->refresh()->push_token)->toBeNull();

    tablet($account, 'off', ['pin' => $samsPin])->assertJsonValidationErrors(['pin' => 'Only Morgan Miles']);
    tablet($account, 'off', ['pin' => 'nope'])->assertJsonValidationErrors('pin');
    expect(Kiosk::query()->count())->toBe(1);

    $pin = givePin($account);
    tablet($account, 'off', ['pin' => $pin])->assertNoContent();
    // The first answer may not have reached the tablet.
    tablet($account, 'off', ['pin' => $pin])->assertNoContent();
    expect(Kiosk::query()->count())->toBe(0);
    tablet($account, 'pin', ['pin' => $samsPin])->assertJsonValidationErrors('kiosk');
});

test('kiosk mode needs permission, a PIN and one of their own active locations', function () {
    $location = makeLocation();
    $account = signInTablet($location);
    $turnOn = fn (Location $at) => tablet($account, 'on', ['location_id' => $at->id]);

    $turnOn(makeLocation('Not theirs'))->assertJsonValidationErrors('kiosk');
    $location->update(['is_active' => false]);
    $turnOn($location)->assertJsonValidationErrors('kiosk');
    $location->update(['is_active' => true]);

    app(StaffLoginService::class)->removePin($account);
    $turnOn($location)->assertJsonValidationErrors(['kiosk' => 'PIN']);
    givePin($account);

    $account->forceFill(['can_use_kiosk_mode' => false])->save();
    $turnOn($location)->assertJsonValidationErrors(['kiosk' => 'permission']);
    $this->actingAs($account, 'staff')->getJson('/api/kiosk')->assertExactJson(['can_use' => false, 'needs_photo' => true, 'locations' => []]);
    expect(Kiosk::query()->count())->toBe(0);
});

test('the owner gives the permission, and taking it away signs out only the kiosk', function () {
    $this->actingAs(User::factory()->create());
    $sam = makeStaff();
    $this->put(route('staff.kiosk-mode', $sam), ['can_use_kiosk_mode' => true])->assertRedirect();
    $this->get(route('staff.edit', $sam))->assertInertia(fn ($page) => $page->where('staff.can_use_kiosk_mode', true));

    $phone = $sam->createToken('Phone')->accessToken;
    $tablet = $sam->createToken('Tablet')->accessToken;
    Kiosk::query()->create(['location_id' => $sam->locations->first()->id, 'personal_access_token_id' => $tablet->id]);

    $this->put(route('staff.kiosk-mode', $sam), ['can_use_kiosk_mode' => false])->assertRedirect();
    expect($sam->tokens()->pluck('id')->all())->toBe([$phone->id])->and(Kiosk::query()->count())->toBe(0);
});

test('only the owner can give the permission and see photos, and only staff can use a kiosk', function () {
    $sam = makeStaff();
    kiosk(givePin($sam), 'clock_in', ['without_shift' => '1'])->assertOk();
    auth()->forgetGuards();

    $this->put(route('staff.kiosk-mode', $sam), ['can_use_kiosk_mode' => true])->assertRedirect(route('login'));
    $this->get(route('attendance-photos.show', AttendancePhoto::sole()))->assertRedirect(route('login'));
    $this->post(route('staff.pin.store', $sam))->assertRedirect(route('login'));
    $this->post(route('pay.finalise'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create(), 'web');
    auth()->shouldUse('web');

    foreach (['on', 'off', 'pin', 'clock'] as $path) {
        $this->postJson("/api/kiosk/{$path}")->assertUnauthorized();
    }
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
    kiosk($pin, 'clock_in', ['photo' => base64_encode('<html></html>')])->assertJsonValidationErrors('photo');
    expect(AttendanceRecord::query()->count())->toBe(0);

    kiosk($pin, 'clock_in')->assertOk();
    kiosk($pin, 'clock_in')->assertOk();
    expect(AttendanceRecord::query()->count())->toBe(1)->and(AttendancePhoto::query()->count())->toBe(1);
});

test('only people with a current PIN can use a kiosk', function () {
    $owner = User::factory()->create();
    $sam = makeStaff();
    $this->actingAs($owner)->post(route('staff.pin.store', $sam))->assertRedirect();
    $old = givePin($sam);
    $new = givePin($sam);
    kiosk($old)->assertJsonValidationErrors('pin');
    kiosk($new)->assertOk();

    $this->actingAs($owner)->delete(route('staff.pin.destroy', $sam))->assertRedirect();
    kiosk($new)->assertJsonValidationErrors('pin');

    $last = givePin($sam);
    $this->actingAs($owner)->patch(route('staff.status', $sam), ['is_active' => false])->assertSessionHasNoErrors();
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

test('a kiosk stops when its location closes', function () {
    $pin = givePin(makeStaff());
    kiosk($pin)->assertOk();

    Location::sole()->update(['is_active' => false]);
    kiosk($pin)->assertJsonValidationErrors('kiosk');
});

test('finalising payroll deletes that period’s photos and nothing else', function () {
    $owner = User::factory()->create();
    $sam = makeStaff();
    $pin = givePin($sam);
    makeShift($sam);
    kiosk($pin, 'clock_in');
    $this->travelTo('2026-12-29 17:00');
    kiosk($pin, 'clock_out');
    $this->travelTo('2027-01-05 09:00');
    kiosk($pin, 'clock_in', ['without_shift' => '1'])->assertOk();
    [$december, $january] = AttendanceRecord::query()->orderBy('id')->get()->all();
    $finalise = fn () => $this->actingAs($owner)->post(route('pay.finalise'), ['period' => 'month', 'date' => '2026-12-01']);

    // Not until everything in it is approved.
    $finalise()->assertSessionHasErrors('finalise');
    expect(AttendancePhoto::query()->count())->toBe(3);

    $this->put(route('records.approve', $december))->assertSessionHasNoErrors();
    $finalise()->assertSessionHasNoErrors();

    expect($december->photos()->count())->toBe(0)
        ->and($january->photos()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([$january->photos->first()->path])
        ->and($december->refresh()->clocked_out_at->format('H:i'))->toBe('17:00')
        ->and(ChangeLog::query()->firstWhere('action', 'payroll finalised')->new_values)->toBe(['period' => '1 Dec 2026 to 31 Dec 2026', 'photos_deleted' => 2]);
    $this->get(route('pay.index', ['period' => 'month', 'date' => '2026-12-01']))->assertInertia(fn ($page) => $page->where('finalised_on', '2027-01-05'));
});

test('payroll cannot be finalised before the period is over', function () {
    makeLocation();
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

test('with photos turned off, none is needed and none is kept', function () {
    $sam = makeStaff();
    makeShift($sam);
    $pin = givePin($sam);
    kiosk($pin)->assertJsonPath('needs_photo', true);

    $sam->locations->first()->update(['takes_kiosk_photos' => false]);
    kiosk($pin)->assertJsonPath('needs_photo', false);
    kiosk($pin, 'clock_in', ['photo' => null])->assertOk()->assertJsonPath('situation', 'working');
    // An older app still sends one.
    kiosk($pin, 'start_break')->assertOk();

    expect(AttendancePhoto::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(AttendanceRecord::sole()->clocked_in_with)->toBe(ClockMethod::Kiosk);
});

test('each location decides whether its kiosk takes photos', function () {
    $noPhotos = makeLocation();
    $noPhotos->update(['takes_kiosk_photos' => false]);
    $photos = makeLocation('Station Road');
    $sam = makeStaff(location: $noPhotos);
    $sam->locations()->attach($photos);
    $pin = givePin($sam);

    kiosk($pin, at: $noPhotos)->assertJsonPath('needs_photo', false);
    kiosk($pin, at: $photos)->assertJsonPath('needs_photo', true);
    kiosk($pin, 'clock_in', ['without_shift' => '1', 'photo' => null], $noPhotos)->assertOk();
    kiosk($pin, 'clock_out', ['photo' => null], $photos)->assertJsonValidationErrors('photo');

    // Each location says so itself. Older apps read the shared one, so one with photos is enough.
    $account = Staff::query()->where('name', 'Morgan Miles High Street')->sole();
    $this->actingAs($account, 'staff')->getJson('/api/kiosk')->assertJsonPath('needs_photo', false);
    $account->locations()->attach($photos);
    $answer = $this->actingAs($account->fresh(), 'staff')->getJson('/api/kiosk')->assertJsonPath('needs_photo', true);
    expect(collect($answer->json('locations'))->pluck('needs_photo', 'id')->all())->toEqual([$noPhotos->id => false, $photos->id => true]);
});

test('a photo of another location is not found', function () {
    kiosk(givePin(makeStaff()), 'clock_in', ['without_shift' => '1'])->assertOk();
    $photo = AttendancePhoto::sole();
    $this->actingAs(User::factory()->create(), 'web');

    $this->get(route('attendance-photos.show', $photo))->assertOk();
    $this->get(route('attendance-photos.show', [makeLocation('Station Road'), $photo]))->assertNotFound();
});

test('an evening shift elsewhere doesn’t stop someone clocking in where the kiosk is', function () {
    [$high, $station] = [makeLocation(), makeLocation('Station Road')];
    $sam = makeStaff(payType: [makePayType(), makePayType(location: $station)]);
    $pin = givePin($sam);
    makeShift($sam, '2026-12-29 18:00', '2026-12-29 22:00', ['location_id' => $high->id]);

    kiosk($pin, at: $station)->assertOk()->assertJsonPath('situation', 'no_shift')->assertJsonPath('location_id', $station->id);
    kiosk($pin, 'clock_in', ['without_shift' => true], $station)->assertOk()->assertJsonPath('situation', 'working');
    expect(AttendanceRecord::query()->sole()->location_id)->toBe($station->id);
    $this->travelTo('2026-12-29 12:00');
    kiosk($pin, 'clock_out', at: $station)->assertOk();

    // The early limit still applies where the shift is.
    kiosk($pin, 'clock_in', ['without_shift' => true], $high)->assertJsonValidationErrors('too_early');
});
