<?php

use App\Enums\Currency;
use App\Enums\RequestType;
use App\Models\BusinessSetting;
use App\Models\Location;
use App\Models\StaffRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function validBusinessSettings(array $changes = []): array
{
    return [
        'brand_name' => 'Corner Cafe',
        'brand_colour' => '#fde047',
        ...$changes,
    ];
}

test('guests cannot see or change the settings', function () {
    $this->get(route('home'))->assertRedirect(route('login'));
    $this->get(route('business-settings.edit'))->assertRedirect(route('login'));
    $this->put(route('business-settings.update'), validBusinessSettings())->assertRedirect(route('login'));

    expect(BusinessSetting::count())->toBe(0);
});

test('there is no public sign-up', function () {
    foreach (['/register', '/admin/register'] as $address) {
        $this->get($address)->assertNotFound();
        $this->post($address)->assertNotFound();
    }
});

test('the whole admin panel, including login, is under /admin', function () {
    $this->get('/')->assertRedirect('/admin');
    $this->get('/admin')->assertRedirect('/admin/login');

    $outside = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => array_intersect(['auth', 'auth:web', 'guest:web'], $route->gatherMiddleware()) !== [] && ! str_starts_with($route->uri(), 'admin'))
        ->map->uri();

    expect($outside->all())->toBe([])
        ->and(route('staff-invite', 'abc123', false))->toBe('/invite/abc123');
});

test('settings start with the values in the build plan', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('business-settings.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/settings')
            ->where('settings.brand_name', config('app.name')));

    $this->get(route('locations.edit', makeLocation()))->assertInertia(fn (Assert $page) => $page
        ->component('business/location-settings')
        ->where('settings.name', 'High Street')
        ->where('settings.late_after_minutes', 5)
        ->where('settings.earliest_clock_in_minutes', 15)
        ->where('settings.missed_clock_out_minutes', 120)
        ->where('settings.auto_approves_records', false)
        ->where('settings.takes_kiosk_photos', true)
        ->where('settings.currency', 'GBP')
        ->has('currencies'));
});

test('the owner can change the settings and there is only ever one row', function () {
    $this->actingAs(User::factory()->create());

    $this->put(route('business-settings.update'), validBusinessSettings(['brand_name' => 'First name']));
    $this->put(route('business-settings.update'), validBusinessSettings())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business-settings.edit'));

    expect(BusinessSetting::count())->toBe(1);
    $this->assertDatabaseHas('business_settings', validBusinessSettings());
});

test('the brand name and logo are shown on every page, including login', function () {
    Storage::fake('public');

    $this->actingAs(User::factory()->create())
        ->put(route('business-settings.update'), validBusinessSettings(['logo' => UploadedFile::fake()->image('logo.png')]));
    $this->post(route('logout'));

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('brand.name', 'Corner Cafe')
        ->where('brand.logoUrl', BusinessSetting::current()->logoUrl()));
});

test('a new logo replaces the old file, and saving without one keeps it', function () {
    Storage::fake('public');
    $this->actingAs(User::factory()->create());

    $this->put(route('business-settings.update'), validBusinessSettings(['logo' => UploadedFile::fake()->image('old.png')]));
    $oldPath = BusinessSetting::current()->logo_path;

    $this->put(route('business-settings.update'), validBusinessSettings());
    expect(BusinessSetting::current()->logo_path)->toBe($oldPath);
    Storage::disk('public')->assertExists($oldPath);

    $this->put(route('business-settings.update'), validBusinessSettings(['logo' => UploadedFile::fake()->image('new.png')]));
    Storage::disk('public')->assertMissing($oldPath);
    Storage::disk('public')->assertExists(BusinessSetting::current()->logo_path);
});

test('the owner can remove the logo, but a new logo wins if both are sent', function () {
    Storage::fake('public');
    $this->actingAs(User::factory()->create());

    $this->put(route('business-settings.update'), validBusinessSettings(['logo' => UploadedFile::fake()->image('old.png')]));
    $oldPath = BusinessSetting::current()->logo_path;

    $this->put(route('business-settings.update'), validBusinessSettings(['remove_logo' => '1']))
        ->assertSessionHasNoErrors();
    expect(BusinessSetting::current()->logo_path)->toBeNull();
    Storage::disk('public')->assertMissing($oldPath);

    $this->put(route('business-settings.update'), validBusinessSettings([
        'remove_logo' => '1',
        'logo' => UploadedFile::fake()->image('new.png'),
    ]));
    Storage::disk('public')->assertExists(BusinessSetting::current()->logo_path);
});

test('wrong settings are refused', function (string $field, mixed $value) {
    $this->actingAs(User::factory()->create())
        ->put(route('business-settings.update'), validBusinessSettings([$field => $value]))
        ->assertSessionHasErrors($field);

    expect(BusinessSetting::count())->toBe(0);
})->with([
    'no brand name' => ['brand_name', ''],
    'colour name' => ['brand_colour', 'red'],
    'short colour code' => ['brand_colour', '#fff'],
    'svg logo' => fn () => ['logo', UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')],
    'logo too large' => fn () => ['logo', UploadedFile::fake()->image('logo.png')->size(1025)],
]);

test('setup creates one owner login only', function () {
    $this->artisan('owner:create')
        ->expectsQuestion('Your name', 'Olivia Owner')
        ->expectsQuestion('Email address', 'Olivia@Example.com')
        ->expectsQuestion('Password', 'a-long-password')
        ->assertSuccessful();

    $owner = User::sole();
    expect($owner->email)->toBe('olivia@example.com')
        ->and(Hash::check('a-long-password', $owner->password))->toBeTrue();

    $this->artisan('owner:create')->assertFailed();
    expect(User::count())->toBe(1);
});

function validLocation(array $changes = []): array
{
    return [
        'name' => 'High Street',
        'address' => '1 High Street, London',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'clock_in_distance_metres' => 100,
        ...$changes,
    ];
}

/** What a location's own Settings page sends. */
function validLocationSettings(array $changes = []): array
{
    return [
        ...validLocation(),
        'late_after_minutes' => 5,
        'earliest_clock_in_minutes' => 15,
        'missed_clock_out_minutes' => 120,
        'auto_approves_records' => false,
        'takes_kiosk_photos' => true,
        'currency' => 'GBP',
        ...$changes,
    ];
}

test('guests cannot see or change locations', function () {
    $location = Location::create(validLocation());

    $this->get(route('locations.index'))->assertRedirect(route('login'));
    $this->post(route('locations.store'), validLocation())->assertRedirect(route('login'));
    $this->put(route('locations.update', $location), validLocationSettings(['name' => 'Changed']))->assertRedirect(route('login'));
    $this->patch(route('locations.status', $location), ['is_active' => false])->assertRedirect(route('login'));

    expect(Location::count())->toBe(1)
        ->and($location->refresh()->name)->toBe('High Street')
        ->and($location->is_active)->toBeTrue();
});

test('the owner can add two locations and change one distance', function () {
    $this->actingAs(User::factory()->create());

    $this->post(route('locations.store'), validLocation())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('locations.index'));
    $this->post(route('locations.store'), validLocation(['name' => 'Station Road']));

    $station = Location::firstWhere('name', 'Station Road');
    $this->put(route('locations.update', $station), validLocationSettings(['name' => 'Station Road', 'clock_in_distance_metres' => 250]))
        ->assertSessionHasNoErrors();

    expect($station->refresh()->clock_in_distance_metres)->toBe(250)
        ->and(Location::firstWhere('name', 'High Street')->clock_in_distance_metres)->toBe(100);
});

test('a deactivated location is kept, listed last and can be activated again', function () {
    $this->actingAs(User::factory()->create());
    $location = Location::create(validLocation(['name' => 'A closed shop']));
    Location::create(validLocation(['name' => 'Open shop']));

    $this->patch(route('locations.status', $location), ['is_active' => '0'])->assertRedirect(route('locations.index'));

    $this->get(route('locations.index'))->assertInertia(fn (Assert $page) => $page
        ->component('business/locations')
        ->has('locations', 2)
        ->where('locations.0.name', 'Open shop')
        ->where('locations.1.name', 'A closed shop')
        ->where('locations.1.is_active', false));

    $this->patch(route('locations.status', $location), ['is_active' => '1']);
    expect($location->refresh()->is_active)->toBeTrue();
});

test('editing a location cannot change its status', function () {
    $location = Location::create(validLocation());

    $this->actingAs(User::factory()->create())
        ->put(route('locations.update', $location), validLocationSettings(['is_active' => '0']));

    expect($location->refresh()->is_active)->toBeTrue();
});

test('wrong location details are refused', function (string $field, mixed $value) {
    $this->actingAs(User::factory()->create())
        ->post(route('locations.store'), validLocation([$field => $value]))
        ->assertSessionHasErrors($field);

    expect(Location::count())->toBe(0);
})->with([
    'no name' => ['name', ''],
    'no address' => ['address', ''],
    'no map point' => ['latitude', ''],
    'latitude off the map' => ['latitude', 90.1],
    'longitude off the map' => ['longitude', -180.1],
    'distance too small' => ['clock_in_distance_metres', 9],
    'distance too large' => ['clock_in_distance_metres', 5001],
]);

test('the owner is told who works only at a location', function () {
    $this->actingAs(User::factory()->create());
    $highStreet = makeLocation();
    $closed = makeLocation('Closed shop');
    $closed->update(['is_active' => false]);
    $stationRoad = makeLocation('Station Road');
    makeStaff('Sam Shaw', location: $highStreet)->locations()->attach($closed);
    makeStaff('Priya Patel', location: $highStreet)->locations()->attach($stationRoad);
    makeStaff('Alex Reed', location: $highStreet)->update(['is_active' => false]);

    $this->get(route('locations.index'))->assertInertia(fn (Assert $page) => $page
        ->where('locations.0.name', 'High Street')->where('locations.0.only_location_of', ['Sam Shaw'])
        ->where('locations.1.name', 'Station Road')->where('locations.1.only_location_of', []));
});

test('a location’s history shows who changed it, and only its own changes', function () {
    $this->actingAs(User::factory()->create(['name' => 'Olive Owner']));
    $this->post(route('locations.store'), validLocation());
    $this->post(route('locations.store'), validLocation(['name' => 'Station Road']));
    $location = Location::firstWhere('name', 'High Street');

    $this->put(route('locations.update', $location), validLocationSettings());
    $this->put(route('locations.update', $location), validLocationSettings(['clock_in_distance_metres' => 250]));
    $this->patch(route('locations.status', $location), ['is_active' => '0']);

    $this->get(route('locations.history', $location))->assertInertia(fn (Assert $page) => $page
        ->component('business/location-history')
        ->has('entries', 3)
        ->where('entries.0.action', 'Location deactivated')
        ->where('entries.1.action', 'Location changed')->where('entries.1.by', 'Olive Owner')
        ->has('entries.1.details', 1)->where('entries.1.details.0.old', '100')->where('entries.1.details.0.new', '250')
        ->where('entries.2.action', 'Location added'));
});

test('guests cannot see a location’s history', function () {
    $this->get(route('locations.history', makeLocation()))->assertRedirect(route('login'));
});

test('changed settings are used straight away', function () {
    expect(BusinessSetting::current()->brand_name)->toBe(config('app.name'));
    $this->actingAs(User::factory()->create())->put(route('business-settings.update'), validBusinessSettings());

    expect(BusinessSetting::current()->brand_name)->toBe('Corner Cafe');
});

test('wrong clock-in rules are refused', function (string $field, mixed $value) {
    $location = makeLocation();

    $this->actingAs(User::factory()->create())
        ->put(route('locations.update', $location), validLocationSettings(['name' => 'Changed', $field => $value]))
        ->assertSessionHasErrors($field);

    expect($location->refresh()->name)->toBe('High Street');
})->with([
    'negative minutes' => ['late_after_minutes', -1],
    'part minutes' => ['earliest_clock_in_minutes', 1.5],
    'clock-in open too early' => ['earliest_clock_in_minutes', 241],
    'no missed clock-out time' => ['missed_clock_out_minutes', 0],
    'unknown currency' => ['currency', 'XYZ'],
]);

test('clock-in rules are saved for one location, with a history', function () {
    $this->actingAs(User::factory()->create(['name' => 'Olive Owner']));
    [$highStreet, $stationRoad] = [makeLocation(), makeLocation('Station Road')];
    $rules = ['late_after_minutes' => 10, 'earliest_clock_in_minutes' => 240, 'missed_clock_out_minutes' => 90, 'auto_approves_records' => true, 'takes_kiosk_photos' => false];

    $this->put(route('locations.update', $highStreet), validLocationSettings($rules))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('locations.edit', $highStreet));

    expect($highStreet->refresh()->only(array_keys($rules)))->toBe($rules)
        ->and($stationRoad->refresh()->late_after_minutes)->toBe(5);
    $this->get(route('locations.history', $highStreet))->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)
        ->where('entries.0.action', 'Location changed')
        ->where('entries.0.by', 'Olive Owner')
        ->where('entries.0.details', fn ($details) => $details->count() === 5 && $details->contains(fn ($detail) => $detail['old'] === '5' && $detail['new'] === '10')));
    $this->get(route('locations.history', $stationRoad))->assertInertia(fn (Assert $page) => $page->has('entries', 0));
});

test('each location has its own currency', function () {
    $this->actingAs(User::factory()->create());
    [$highStreet, $dublin] = [makeLocation(), makeLocation('Dublin')];

    $this->put(route('locations.update', $dublin), validLocationSettings(['name' => 'Dublin', 'currency' => 'EUR']))->assertSessionHasNoErrors();

    expect($dublin->refresh()->currency)->toBe(Currency::EUR)->and($highStreet->refresh()->currency)->toBe(Currency::GBP);
    $this->get(route('pay-types.index', $dublin))->assertInertia(fn (Assert $page) => $page->where('location.currency', 'EUR'));
    $this->get(route('locations.history', $dublin))->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.details.0', ['label' => 'Currency', 'old' => 'GBP', 'new' => 'EUR', 'is_changed' => true]));
});

test('without an active location, the owner is sent to add one', function () {
    makeLocation()->update(['is_active' => false]);

    $this->actingAs(User::factory()->create())->get(route('home'))->assertRedirect(route('locations.index'));
});

test('the only active location opens by itself', function () {
    makeLocation('Closed shop')->update(['is_active' => false]);
    $open = makeLocation('Open shop');

    $this->actingAs(User::factory()->create())->get(route('home'))->assertRedirect(route('attendance.today', $open));
});

test('with several active locations, the owner chooses one', function () {
    $this->travelTo('2026-12-29 12:00');
    makeLocation('Closed shop')->update(['is_active' => false]);
    [$station, $high] = [makeLocation('Station Road'), makeLocation('High Street')];
    $sam = makeStaff(location: $high);
    makeRecord($sam, '2026-12-29 09:00', null);
    makeRecord($sam, '2026-12-28 09:00', '2026-12-28 17:00');
    $sam->locations()->attach($station);
    StaffRequest::query()->create(['staff_id' => $sam->id, 'location_id' => $high->id, 'type' => RequestType::Other, 'day' => '2026-12-29', 'message' => 'Here']);
    // This one could be about either.
    StaffRequest::query()->create(['staff_id' => $sam->id, 'type' => RequestType::Other, 'day' => '2026-12-29', 'message' => 'Where?']);

    $this->actingAs(User::factory()->create())->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->component('business/choose-location')
        ->has('choices', 2)
        ->where('choices.0.name', 'High Street')->where('choices.0.working_count', 1)->where('choices.0.request_count', 2)
        ->where('choices.1.name', 'Station Road')->where('choices.1.working_count', 0)->where('choices.1.request_count', 1)
        ->where('location', null)
        ->has('locationChoices', 2));
});

test('every page of a location says which one is open', function () {
    makeLocation();
    $station = makeLocation('Station Road');

    $this->actingAs(User::factory()->create())->get(route('attendance.today', $station))->assertInertia(fn (Assert $page) => $page
        ->where('location', ['id' => $station->id, 'name' => 'Station Road', 'is_active' => true, 'currency' => 'GBP'])
        ->where('locationChoices.0.name', 'High Street')->where('locationChoices.1.name', 'Station Road'));
});
