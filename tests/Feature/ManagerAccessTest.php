<?php

use App\Enums\KioskAction;
use App\Enums\PayKind;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\AttendancePhoto;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\PayType;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Staff\StaffService;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/** Pages anyone can open without logging in. */
const PUBLIC_ROUTES = ['login', 'login.store', 'password.request', 'password.email', 'password.reset', 'password.update', 'manager-invite', 'manager-invite.accept'];

/** What a manager can open besides their locations. Any other route is expected to be the owner's. */
const MANAGER_ROUTES = [
    'home', 'logout', 'admin/settings', 'profile.edit', 'profile.update', 'security.edit', 'user-password.update',
    'password.confirm', 'password.confirm.store', 'password.confirmation', 'staff.index', 'staff.create', 'staff.store',
];

/** About one person, so only for managers of one of their locations. */
const PERSON_ROUTES = [
    'staff.edit', 'staff.update', 'staff.remove-location', 'staff.pay', 'staff.invite', 'staff.pin.store', 'staff.pin.destroy', 'staff.kiosk-mode',
];

beforeEach(function () {
    $this->travelTo('2026-12-30 12:00');
    Notification::fake();
    Storage::fake('local');
    $this->high = makeLocation();
    $this->station = makeLocation('Station Road');
    $this->owner = User::factory()->create(['name' => 'Olive Owner']);
});

function managerOf(Location ...$locations): User
{
    return User::factory()->manager(...$locations)->create(['name' => 'Morgan Miles']);
}

function payManagerOf(Location ...$locations): User
{
    return User::factory()->manager(...$locations)->managesPay()->create(['name' => 'Morgan Miles']);
}

function routeName(RouteDefinition $route): string
{
    return $route->getName() ?? $route->uri();
}

/** @return Collection<int, RouteDefinition> every route of the admin panel */
function adminRoutes(): Collection
{
    return collect(Route::getRoutes()->getRoutes())->filter(fn (RouteDefinition $route) => Str::is(['admin', 'admin/*'], $route->uri()))->values();
}

/** @return Collection<int, RouteDefinition> the ones of a single location */
function locationRoutes(): Collection
{
    return adminRoutes()->filter(fn (RouteDefinition $route) => Str::startsWith($route->uri(), 'admin/locations/{location}/') && routeName($route) !== 'locations.status')->values();
}

/**
 * One of everything at a location, to fill in any address.
 *
 * @return array<string, int|string>
 */
function thingsAt(Location $location, ?User $manager = null): array
{
    $staff = makeStaff('Sam Shaw', hourly(98765, location: $location));
    $record = makeRecord(makeShift($staff), '2026-12-29 08:50', '2026-12-29 17:00');
    Storage::disk(AttendancePhoto::DISK)->put('photo.jpg', 'photo');

    return [
        'location' => $location->id,
        'staff' => $staff->id,
        'shift' => makeShift($staff, '2027-01-05 09:00', '2027-01-05 17:00')->id,
        'record' => $record->id,
        'photo' => $record->photos()->create(['action' => KioskAction::ClockIn, 'path' => 'photo.jpg', 'taken_at' => now()])->id,
        'payType' => $location->payTypes()->firstOrFail()->id,
        'staffRequest' => StaffRequest::query()->create(['staff_id' => $staff->id, 'location_id' => $location->id, 'attendance_record_id' => $record->id, 'type' => RequestType::Other, 'day' => '2026-12-29'])->id,
        'manager' => $manager->id ?? 0,
        'code' => 'code',
        'token' => 'token',
    ];
}

/**
 * Open a route's address. A new kind of parameter must be added to thingsAt().
 *
 * @param  array<string, int|string>  $things
 */
function openRoute(RouteDefinition $route, array $things): TestResponse
{
    $address = preg_replace_callback('/\{(\w+)\}/', fn (array $match) => (string) $things[$match[1]], $route->uri());

    return test()->call($route->methods()[0], "/{$address}");
}

/** @return Collection<int, string> the names of routes that didn't answer with this status */
function routesNotAnswering(int $status, Collection $routes, array $things): Collection
{
    return $routes->reject(fn (RouteDefinition $route) => openRoute($route, $things)->getStatusCode() === $status)->map(routeName(...))->values();
}

/** The person's own staff record, linked in each way it can be. */
function ownStaff(User $manager, string $link): Staff
{
    $staff = makeStaff('Morgan Miles', [manager(test()->high), hourly(1500, location: test()->station)]);

    if ($link === 'chosen by the owner') {
        $manager->forceFill(['staff_id' => $staff->id])->save();

        return $staff;
    }

    $manager->update(['email' => $staff->email]);

    if ($link === 'same email, then changed') {
        test()->actingAs($manager)->patch(route('profile.update'), ['name' => 'Someone Else', 'email' => 'new@example.com'])->assertSessionHasNoErrors();
    }

    return $staff;
}

dataset('own record links', ['chosen by the owner', 'same email', 'same email, then changed']);

/** Everything about someone's hours and pay. */
function workOf(Staff $staff): array
{
    return array_map(
        fn (string $table) => DB::table($table)->where('staff_id', $staff->id)->get()->toArray(),
        ['attendance_records' => 'attendance_records', 'staff_pay_types' => 'staff_pay_types', 'overtime_approvals' => 'overtime_approvals', 'part_month_salaries' => 'part_month_salaries', 'staff_requests' => 'staff_requests'],
    );
}

function newStaff(Location $location, array $changes = []): array
{
    return ['name' => 'Priya Patel', 'email' => 'priya@example.com', 'start_date' => '2026-12-30', 'location_ids' => [$location->id], ...$changes];
}

// Every route

test('every admin route needs a login, except the login pages', function () {
    $things = thingsAt($this->high);

    foreach (adminRoutes()->reject(fn (RouteDefinition $route) => in_array(routeName($route), PUBLIC_ROUTES, true)) as $route) {
        $response = openRoute($route, $things);
        expect($response->headers->get('Location'))->toBe(route('login'), routeName($route));
    }
});

test('every route of a location is “not found” to a manager of another one', function () {
    $things = thingsAt($this->high);
    expect(locationRoutes()->count())->toBeGreaterThan(30);

    $this->actingAs(payManagerOf($this->station));
    expect(routesNotAnswering(404, locationRoutes(), $things)->all())->toBe([]);

    // The same addresses do exist, so it isn’t a wrong address that is not found.
    $this->actingAs($this->owner);
    foreach (locationRoutes() as $route) {
        DB::beginTransaction();
        expect(openRoute($route, $things)->getStatusCode())->not->toBe(404, routeName($route));
        DB::rollBack();
    }
});

test('someone else’s staff are “not found”', function () {
    $things = thingsAt($this->high);
    $routes = adminRoutes()->filter(fn (RouteDefinition $route) => in_array(routeName($route), PERSON_ROUTES, true));

    $this->actingAs(payManagerOf($this->station));
    expect($routes)->toHaveCount(count(PERSON_ROUTES))
        ->and(routesNotAnswering(404, $routes, $things)->all())->toBe([])
        // Nor through a location they do have.
        ->and(routesNotAnswering(404, $routes, [...$things, 'location' => $this->station->id])->all())->toBe([]);
});

test('every other route is refused to managers', function () {
    $manager = payManagerOf($this->high);
    $things = thingsAt($this->high, $manager);
    $ownerRoutes = adminRoutes()
        ->reject(fn (RouteDefinition $route) => in_array(routeName($route), [...PUBLIC_ROUTES, ...MANAGER_ROUTES, ...PERSON_ROUTES, ...locationRoutes()->map(routeName(...))], true));

    $this->actingAs($manager);
    expect($ownerRoutes->map(routeName(...))->all())->toContain('locations.store', 'locations.status', 'managers.update', 'staff.status', 'business-settings.update', 'test-tools.time')
        ->and(routesNotAnswering(403, $ownerRoutes, $things)->all())->toBe([]);
});

test('every pay route is refused without permission to manage pay', function () {
    $things = thingsAt($this->high);
    $payRoutes = adminRoutes()->filter(fn (RouteDefinition $route) => Str::contains($route->uri(), '/pay'));

    $this->actingAs(managerOf($this->high));
    expect($payRoutes->count())->toBeGreaterThanOrEqual(12)
        ->and(routesNotAnswering(403, $payRoutes, $things)->all())->toBe([]);

    $this->actingAs(payManagerOf($this->high))->get(route('pay.index', $this->high))->assertOk();
    $this->get(route('pay-types.index', $this->high))->assertOk();
});

test('a manager without permission sees no pay on any page', function () {
    $things = thingsAt($this->high);
    PayType::query()->sole()->update(['name' => 'Zebra rate']);
    $sam = Staff::sole();
    approvedRecord($sam, '2026-11-03 09:00', '2026-11-03 17:00', '2026-11-03 09:00', '2026-11-03 17:00');
    $this->actingAs($this->owner)->post(route('pay.finalise', $this->high), ['period' => 'month', 'date' => '2026-11-01'])->assertSessionHasNoErrors();
    app(StaffService::class)->changePayType($sam, makePayType(PayKind::SalaryOvertime, amounts: ['yearly_salary_pence' => 9876500], location: $this->high), today());
    PayType::query()->latest('id')->first()->update(['name' => 'Zebra salary']);
    $this->get(route('staff.edit', $sam))->assertSee('Zebra rate')->assertSee('98765');

    $this->actingAs(managerOf($this->high));
    $pages = adminRoutes()->filter(fn (RouteDefinition $route) => $route->methods()[0] === 'GET' && ! Str::contains($route->uri(), 'photo'));
    $opened = 0;

    foreach ($pages as $route) {
        $response = openRoute($route, $things);

        if ($response->getStatusCode() === 200) {
            $opened++;
            $response->assertDontSee('Zebra')->assertDontSee('98765')->assertDontSee('_pence');
        }
    }

    expect($opened)->toBeGreaterThan(9);
    $this->get(route('staff.index'))->assertInertia(fn (Assert $page) => $page->where('staff.0.pay_types', []));
    $this->get(route('staff.create'))->assertInertia(fn (Assert $page) => $page->where('locations.0.pay_types', [])->where('auth.can_manage_pay', false));
    $this->get(route('staff.edit', $sam))->assertInertia(fn (Assert $page) => $page->where('staff.pay', [])->where('can.change_pay', false));
});

test('no page mentions a location the manager doesn’t have', function () {
    $things = thingsAt($this->high);
    $sam = Staff::sole();
    $sam->locations()->attach($this->station);
    app(StaffService::class)->changePayType($sam, hourly(87654, location: $this->station), $sam->start_date);
    makeRecord($sam, '2026-12-28 09:00', '2026-12-28 17:00', changes: ['location_id' => $this->station->id]);
    makeShift($sam, '2027-01-06 09:00', '2027-01-06 17:00', ['location_id' => $this->station->id]);
    makeStaff('Priya Patel', location: $this->station);

    $this->actingAs(payManagerOf($this->high));

    foreach (adminRoutes()->filter(fn (RouteDefinition $route) => $route->methods()[0] === 'GET' && ! Str::contains($route->uri(), ['photo', 'export'])) as $route) {
        openRoute($route, $things)->assertDontSee('Station Road')->assertDontSee('Priya Patel')->assertDontSee('87654');
    }

    $this->get(route('staff.edit', $sam))->assertInertia(fn (Assert $page) => $page
        ->where('staff.location_ids', [$this->high->id])->has('staff.pay', 1)->where('staff.future_shifts', []));
});

test('the staff app’s login doesn’t open the admin panel', function () {
    $things = thingsAt($this->high);
    $sam = Staff::sole();
    $this->withToken($sam->createToken('iPhone')->plainTextToken);
    $this->getJson('/api/me')->assertOk();
    auth()->forgetGuards();
    auth()->shouldUse('web');

    $this->get(route('home'))->assertRedirect(route('login'));
    $this->getJson(route('attendance.today', $this->high))->assertUnauthorized();
    $this->putJson(route('records.approve', [$this->high, $things['record']]))->assertUnauthorized();
});

// Choosing a location

test('a manager with one location goes straight to it', function () {
    $this->actingAs(managerOf($this->high))->get(route('home'))->assertRedirect(route('attendance.today', $this->high));
    $this->get(route('attendance.today', $this->high))->assertInertia(fn (Assert $page) => $page
        ->where('location.name', 'High Street')
        ->has('locationChoices', 1)
        ->where('auth.user.is_owner', false)
        ->where('hasTestTools', false));
});

test('a manager with several chooses from theirs, without inactive ones', function () {
    $park = makeLocation('Park Lane');
    $closed = makeLocation('Closed');
    $closed->update(['is_active' => false]);
    $this->actingAs(managerOf($this->high, $park, $closed));

    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->component('business/choose-location')
        ->has('choices', 2)->where('choices.0.name', 'High Street')->where('choices.1.name', 'Park Lane')
        ->has('locationChoices', 2));
    $this->get(route('attendance.today', $closed))->assertNotFound();
    $this->actingAs($this->owner)->get(route('attendance.today', $closed))->assertOk();
});

test('taking away the last location ends access at once', function () {
    $manager = managerOf($this->high);
    $this->actingAs($manager)->get(route('attendance.today', $this->high))->assertOk();

    $this->actingAs($this->owner)->put(route('managers.update', $manager), ['name' => 'Morgan Miles', 'email' => $manager->email, 'can_manage_pay' => '0', 'auto_approves_own_hours' => '0', 'location_ids' => []])->assertSessionHasNoErrors();

    $this->actingAs($manager->fresh())->get(route('attendance.today', $this->high))->assertNotFound();
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->component('business/choose-location')->has('choices', 0));
    $this->get(route('staff.index'))->assertInertia(fn (Assert $page) => $page->has('staff', 0));
    $this->post(route('staff.store'), newStaff($this->high))->assertSessionHasErrors('location_ids.0');
});

test('a manager runs their location, and the history has their name', function () {
    $sam = makeStaff();
    $this->actingAs(managerOf($this->high));

    $this->post(route('shifts.store'), ['staff_id' => $sam->id, 'day' => '2026-12-31', 'start' => '09:00', 'end' => '17:00', 'planned_break_minutes' => 30])->assertSessionHasNoErrors();
    $this->post(route('rota.publish'), ['week' => '2026-12-28'])->assertSessionHasNoErrors();
    expect(Shift::sole()->published_at)->not->toBeNull();

    $record = makeRecord($sam, '2026-12-29 09:10', '2026-12-29 17:00');
    $this->put(route('records.update', $record), ['clocked_in' => '2026-12-29T09:00', 'clocked_out' => '2026-12-29T17:00', 'breaks' => [], 'reason' => 'Asked'])->assertSessionHasNoErrors();
    $this->put(route('records.approve', $record))->assertSessionHasNoErrors();
    $this->get(route('records.show', $record))->assertInertia(fn (Assert $page) => $page->where('history.0.action', 'Approved')->where('history.0.by', 'Morgan Miles'));

    $request = StaffRequest::query()->create(['staff_id' => $sam->id, 'location_id' => $this->high->id, 'type' => RequestType::Other, 'day' => '2026-12-29']);
    $this->put(route('requests.update', $request), ['decision' => 'reject', 'note' => 'No'])->assertSessionHasNoErrors();
    expect($request->refresh()->status)->toBe(RequestStatus::Rejected);

    $this->put(route('locations.update'), [
        ...$this->high->fresh()->only(['name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'earliest_clock_in_minutes', 'missed_clock_out_minutes', 'auto_approves_records', 'takes_kiosk_photos']),
        'currency' => 'GBP',
        'late_after_minutes' => 7,
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($this->high->refresh()->late_after_minutes)->toBe(7);
    $this->get(route('locations.history'))->assertInertia(fn (Assert $page) => $page->where('entries.0.action', 'Location changed')->where('entries.0.by', 'Morgan Miles'));
});

// Their own hours and pay

test('a manager can’t change their own hours or pay', function (string $link) {
    $manager = payManagerOf($this->high, $this->station);
    $own = ownStaff($manager, $link);
    $open = makeRecord(makeShift($own), '2026-12-29 08:45', '2026-12-29 17:00');
    $approved = approvedRecord($own, '2026-12-28 09:00', '2026-12-28 17:00', '2026-12-28 09:00', '2026-12-28 17:00');
    $request = StaffRequest::query()->create(['staff_id' => $own->id, 'location_id' => $this->high->id, 'type' => RequestType::Other, 'day' => '2026-12-29']);
    $times = ['clocked_in' => '2026-12-27T09:00', 'clocked_out' => '2026-12-27T17:00', 'breaks' => [], 'reason' => 'Mine'];
    $before = workOf($own);
    $details = $own->fresh()->getAttributes();
    $this->actingAs($manager->fresh());

    $this->post(route('records.store'), ['staff_id' => $own->id, ...$times])->assertForbidden();
    $this->put(route('records.update', $open), $times)->assertForbidden();
    $this->put(route('records.approve', $open))->assertForbidden();
    $this->put(route('records.reopen', $approved), ['reason' => 'Mine'])->assertForbidden();
    $this->put(route('records.move', $open), ['location_id' => $this->station->id, 'reason' => 'Mine'])->assertForbidden();
    $this->put(route('requests.update', $request), ['decision' => 'accept'])->assertForbidden();
    $this->put(route('pay.overtime', $own), ['week' => '2026-12-28', 'minutes' => 60])->assertForbidden();
    $this->put(route('pay.part-month', $own), ['month' => '2026-12-01', 'amount' => '9999'])->assertForbidden();
    $this->post(route('staff.pay', $own), ['pay_type_id' => hourly(9900, location: $this->high)->id, 'starts_on' => '2026-12-30'])->assertForbidden();
    $this->delete(route('staff.remove-location', [$own, $this->high]))->assertForbidden();
    $this->put(route('staff.update', $own), newStaff($this->high))->assertForbidden();
    $this->post(route('staff.invite', $own))->assertForbidden();
    $this->post(route('staff.pin.store', $own))->assertForbidden();
    $this->delete(route('staff.pin.destroy', $own))->assertForbidden();
    $this->put(route('staff.kiosk-mode', $own), ['can_use_kiosk_mode' => true])->assertForbidden();

    // Lists leave their own out without a word.
    $this->put(route('records.early-starts'), ['ids' => [$open->id], 'counts' => true])->assertSessionHasNoErrors();
    $this->put(route('records.approve-many'), ['ids' => [$open->id]])->assertSessionHasNoErrors();

    expect(workOf($own))->toEqual($before)
        ->and($own->fresh()->getAttributes())->toBe($details)
        ->and($own->locations()->count())->toBe(2);
    $this->get(route('attendance.today'))->assertInertia(fn (Assert $page) => $page->where('auth.own_staff_id', $own->id));
    $this->get(route('records.create'))->assertInertia(fn (Assert $page) => $page->has('staff', 0));
    $this->get(route('staff.edit', $own))->assertInertia(fn (Assert $page) => $page->where('can', ['edit' => false, 'change_pay' => false, 'remove_location' => false, 'change_status' => false]));

    // The owner can.
    $this->actingAs($this->owner)->put(route('records.early-starts'), ['ids' => [$open->id], 'counts' => true]);
    $this->put(route('records.approve', $open))->assertSessionHasNoErrors();
    expect($open->refresh()->approved_at)->not->toBeNull();
})->with('own record links');

test('approving several leaves out a manager’s own and approves the rest', function () {
    $manager = managerOf($this->high);
    $mine = makeRecord(makeShift(ownStaff($manager, 'same email'), changes: ['planned_break_minutes' => 0]), '2026-12-29 09:00', '2026-12-29 17:00');
    $theirs = makeRecord(makeShift(makeStaff(location: $this->high), changes: ['planned_break_minutes' => 0]), '2026-12-29 09:00', '2026-12-29 17:00');

    $this->actingAs($manager->fresh())->put(route('records.approve-many'), ['ids' => [$mine->id, $theirs->id]])->assertSessionHasNoErrors();

    expect($mine->refresh()->approved_at)->toBeNull()->and($theirs->refresh()->approved_at)->not->toBeNull();
});

test('a manager can’t change the amounts of a pay type they are on', function (string $link) {
    $manager = payManagerOf($this->high, $this->station);
    ownStaff($manager, $link);
    $own = $this->high->payTypes()->sole();
    $other = hourly(1300, location: $this->high);
    $input = ['name' => 'Renamed', 'kind' => 'hourly', 'hourly_rate' => '99', 'paid_break_minutes' => 60, 'starts_on' => '2026-12-30', 'paid_break_starts_on' => '2026-12-30'];
    $this->actingAs($manager->fresh());

    $this->put(route('pay-types.update', $own), [...$input, 'kind' => 'salary_overtime', 'yearly_salary' => '90000', 'contracted_hours' => '40', 'overtime_rate' => '99'])->assertForbidden();
    expect($own->fresh()->rateOn(today())->yearly_salary_pence)->toBe(3200000);
    $this->put(route('pay-types.update', $other), $input)->assertSessionHasNoErrors();
    expect($other->fresh()->rateOn(today())->hourly_rate_pence)->toBe(9900);

    $this->get(route('pay-types.index'))->assertInertia(fn (Assert $page) => $page
        ->where('payTypes', fn ($payTypes) => collect($payTypes)->pluck('is_own', 'id')->sortKeys()->all() === [$own->id => true, $other->id => false]));
})->with('own record links');

// Staff

test('the staff list and pages show only people at the manager’s locations', function () {
    $sam = makeStaff(location: $this->high);
    $priya = makeStaff('Priya Patel', location: $this->station);
    $this->actingAs(payManagerOf($this->high));

    $this->get(route('staff.index', ['status' => 'all']))->assertInertia(fn (Assert $page) => $page->has('staff', 1)->where('staff.0.name', 'Sam Shaw')->has('locations', 1));
    $this->get(route('staff.index', ['location' => $this->station->id]))->assertInertia(fn (Assert $page) => $page->has('staff', 0));
    $this->get(route('staff.edit', $sam))->assertOk();
    $this->get(route('staff.edit', $priya))->assertNotFound();
    $this->get(route('attendance.index', ['staff' => $priya->id]))->assertDontSee('Priya Patel');
    $this->get(route('rota.index', ['view' => 'person', 'staff' => $priya->id]))->assertDontSee('Priya Patel');
});

test('trying someone from another location doesn’t give away their name', function () {
    $priya = makeStaff('Priya Patel', location: $this->station);
    $this->actingAs(managerOf($this->high))->post(route('shifts.store'), ['staff_id' => $priya->id, 'day' => '2026-12-31', 'start' => '09:00', 'end' => '17:00', 'planned_break_minutes' => 30])
        ->assertSessionHasErrors('staff_id');
    expect(session('errors')->first('staff_id'))->not->toContain('Priya');

    $this->put(route('rota.off'), ['staff_id' => $priya->id, 'day' => '2026-12-31', 'is_off' => true])->assertNotFound();
    $this->post(route('records.store'), ['staff_id' => $priya->id, 'clocked_in' => '2026-12-29T09:00', 'clocked_out' => '2026-12-29T17:00', 'breaks' => [], 'reason' => 'Test'])
        ->assertSessionHasErrors(['staff_id' => 'This person is not assigned to this location.']);
});

test('a manager adds and changes staff only at their own locations', function () {
    $this->actingAs(managerOf($this->high));

    $this->post(route('staff.store'), newStaff($this->high, ['location_ids' => [$this->high->id, $this->station->id]]))->assertSessionHasErrors('location_ids.1');
    expect(Staff::query()->count())->toBe(0);

    // Someone who can manage pay chooses it later.
    $this->post(route('staff.store'), newStaff($this->high, ['pay_type_ids' => [$this->high->id => hourly(9900)->id], 'pin' => '123456']))->assertSessionHasNoErrors()->assertInertiaFlash('kioskPin', '123456');
    $priya = Staff::sole();
    expect($priya->locations->modelKeys())->toBe([$this->high->id])->and($priya->payHistory)->toHaveCount(0);

    $this->put(route('staff.update', $priya), newStaff($this->high, ['name' => 'Priya Shah', 'is_active' => false]))->assertSessionHasNoErrors();
    expect($priya->refresh()->name)->toBe('Priya Shah')->and($priya->is_active)->toBeTrue();
    $this->put(route('staff.update', $priya), newStaff($this->station))->assertSessionHasErrors('location_ids.0');
    $this->post(route('staff.invite', $priya))->assertSessionHasNoErrors();

    $this->actingAs(payManagerOf($this->high))->get(route('pay.index'))->assertOk();
    $this->post(route('staff.pay', $priya), ['pay_type_id' => hourly(1300)->id, 'starts_on' => '2026-12-30'])->assertSessionHasNoErrors();
    expect($priya->refresh()->payRateOn(today(), $this->high->id)->hourly_rate_pence)->toBe(1300);
});

test('a manager who manages pay must choose it, from their own locations', function () {
    $this->actingAs(payManagerOf($this->high));

    $this->post(route('staff.store'), newStaff($this->high))->assertSessionHasErrors("pay_type_ids.{$this->high->id}");
    $this->post(route('staff.store'), newStaff($this->high, ['pay_type_ids' => [$this->high->id => hourly(1300, location: $this->station)->id]]))->assertSessionHasErrors("pay_type_ids.{$this->high->id}");
    $this->post(route('staff.store'), newStaff($this->high, ['pay_type_ids' => [$this->high->id => hourly(1300)->id]]))->assertSessionHasNoErrors();
    $this->post(route('staff.pay', Staff::sole()), ['pay_type_id' => $this->station->payTypes()->sole()->id, 'starts_on' => '2026-12-31'])->assertSessionHasErrors('pay_type_id');
});

test('someone already on the staff list is for the owner to share', function () {
    makeStaff('Priya Patel', location: $this->station)->update(['email' => 'priya@example.com']);

    $this->actingAs(managerOf($this->high))->post(route('staff.store'), newStaff($this->high))
        ->assertSessionHasErrors(['email' => 'This person is already on the staff list. Ask the owner to add them to your location.']);
});

test('someone shared with another manager’s location can only be taken off', function () {
    $sam = makeStaff(payType: [hourly(1200), hourly(1300, location: $this->station)]);
    $shift = makeShift($sam, '2027-01-05 09:00', '2027-01-05 17:00', ['location_id' => $this->high->id]);
    makeShift($sam, '2027-01-06 09:00', '2027-01-06 17:00', ['location_id' => $this->station->id]);
    $this->actingAs(payManagerOf($this->high));

    $this->get(route('staff.edit', $sam))->assertInertia(fn (Assert $page) => $page->where('can', ['edit' => false, 'change_pay' => true, 'remove_location' => true, 'change_status' => false]));
    $this->put(route('staff.update', $sam), newStaff($this->high))->assertForbidden();
    $this->post(route('staff.invite', $sam))->assertForbidden();
    $this->post(route('staff.pin.store', $sam))->assertForbidden();

    $this->delete(route('staff.remove-location', [$sam, $this->station]))->assertNotFound();
    $this->delete(route('staff.remove-location', [$sam, $this->high]))->assertSessionHasErrors('location');
    $shift->delete();
    $this->delete(route('staff.remove-location', [$sam, $this->high]))->assertSessionHasNoErrors()->assertRedirect(route('staff.index'));

    $sam->refresh();
    expect($sam->locations->modelKeys())->toBe([$this->station->id])
        ->and($sam->name)->toBe('Sam Shaw')
        ->and($sam->payTypeOn(today()->addDay(), $this->high->id))->toBeNull()
        ->and($sam->payRateOn(today()->addDay(), $this->station->id)->hourly_rate_pence)->toBe(1300);
    $this->get(route('staff.edit', $sam))->assertNotFound();

    $this->actingAs(managerOf($this->station))->delete(route('staff.remove-location', [$sam, $this->station]))->assertSessionHasErrors('location');
    expect($sam->locations()->count())->toBe(1);
});

test('someone with an inactive location is the owner’s to edit', function () {
    $sam = makeStaff(payType: [hourly(1200), hourly(1300, location: $this->station)]);
    $this->actingAs(managerOf($this->high, $this->station));
    $this->get(route('staff.edit', $sam))->assertInertia(fn (Assert $page) => $page->where('can.edit', true));

    $this->station->update(['is_active' => false]);
    $this->actingAs(User::query()->where('is_owner', false)->sole())->put(route('staff.update', $sam), newStaff($this->high))->assertForbidden();
});

// Between locations

test('a record moves only to another location the manager has', function () {
    $park = makeLocation('Park Lane');
    $sam = makeStaff(payType: [hourly(1200), hourly(1200, location: $this->station), hourly(1200, location: $park)]);
    $record = makeRecord($sam, '2026-12-29 09:00', '2026-12-29 17:00', changes: ['location_id' => $this->high->id]);
    $move = fn (Location $to) => $this->put(route('records.move', $record), ['location_id' => $to->id, 'reason' => 'Wrong place']);
    $this->actingAs(managerOf($this->high, $park));

    $this->get(route('records.show', $record))->assertInertia(fn (Assert $page) => $page->has('otherLocations', 1)->where('otherLocations.0.name', 'Park Lane'));
    $move($this->station)->assertNotFound();
    expect($record->refresh()->location_id)->toBe($this->high->id);
    $move($park)->assertSessionHasNoErrors();
    expect($record->refresh()->location_id)->toBe($park->id);
});

test('pay types are copied only from locations the manager has', function () {
    $park = makeLocation('Park Lane');
    $stations = hourly(1111, location: $this->station);
    $parks = hourly(2222, location: $park);
    $this->actingAs(payManagerOf($this->high, $park));

    $this->get(route('pay-types.index'))->assertInertia(fn (Assert $page) => $page->has('elsewhere', 1)->where('elsewhere.0.id', $parks->id));
    $this->post(route('pay-types.copy'), ['pay_type_id' => $stations->id])->assertNotFound();
    $this->post(route('pay-types.copy'), ['pay_type_id' => $parks->id])->assertSessionHasNoErrors();
    expect($this->high->payTypes()->sole()->name)->toBe($parks->name)
        ->and(ChangeLog::query()->latest('id')->first()->user->name)->toBe('Morgan Miles');
});

test('a manager can’t add themselves as staff and choose their own pay', function () {
    $manager = payManagerOf($this->high);

    $this->actingAs($manager)
        ->post(route('staff.store'), newStaff($this->high, ['email' => $manager->email, 'pay_type_ids' => [$this->high->id => hourly(9900)->id]]))
        ->assertSessionHasErrors(['email' => 'This is your own email. Ask the owner to add you as staff.']);
    expect(Staff::query()->count())->toBe(0);
});

test('changing the email of a manager’s staff record keeps it theirs', function () {
    $manager = managerOf($this->high);
    $staff = makeStaff('Morgan Miles', location: $this->high);
    $staff->update(['email' => $manager->email]);

    app(StaffService::class)->update($staff, ['email' => 'new@example.com'], [$this->high->id]);

    expect($manager->refresh()->ownStaffId())->toBe($staff->id);
});

test('the staff list doesn’t show who also works at a location someone doesn’t manage', function () {
    makeStaff(payType: [makePayType(location: $this->high), makePayType(location: $this->station)]);
    $listFor = fn (Location $location) => $this->get(route('staff.index', ['location' => $location->id]));
    $this->actingAs(managerOf($this->high));

    $listFor($this->high)->assertInertia(fn (Assert $page) => $page->has('staff', 1));
    $listFor($this->station)->assertInertia(fn (Assert $page) => $page->has('staff', 0));
});
