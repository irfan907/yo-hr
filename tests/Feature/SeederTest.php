<?php

use App\Models\AttendanceRecord;
use App\Models\BusinessSetting;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Attendance\AttendanceService;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

it('saves the starting settings and no made-up data, even on the live copy', function () {
    app()->detectEnvironment(fn () => 'production');

    artisan('db:seed', ['--force' => true])->assertSuccessful();

    expect(BusinessSetting::query()->sole()->brand_name)->toBe(config('app.name'))
        ->and(User::query()->count())->toBe(0)
        ->and(Staff::query()->count())->toBe(0)
        ->and(Location::query()->count())->toBe(0);
});

it('keeps settings that are already saved', function () {
    BusinessSetting::current()->fill(['brand_name' => 'Mine', 'brand_colour' => '#123456'])->save();

    artisan('db:seed')->assertSuccessful();

    expect(BusinessSetting::query()->sole()->only(['brand_name', 'brand_colour']))->toBe(['brand_name' => 'Mine', 'brand_colour' => '#123456']);
});

// A Monday morning, a Saturday night, just after midnight, and the weeks the clocks change.
it('adds test data for every part of the system, whatever the day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now));

    artisan('db:seed', ['class' => 'DemoSeeder'])->assertSuccessful();

    $lastMonday = CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY)->subWeek();
    $lastWeek = Location::query()->get()->flatMap(fn (Location $location) => app(AttendanceService::class)->list($lastMonday, $lastMonday->addDays(6), $location));

    expect($lastWeek->pluck('flags')->flatten(1)->pluck('value')->unique()->values()->all())->toEqualCanonicalizing([
        'early_start', 'late', 'left_early', 'finished_late', 'absent', 'missed_clock_out', 'break_not_recorded', 'unscheduled', 'location_not_confirmed',
    ])
        ->and(StaffRequest::query()->where('status', 'waiting')->count())->toBe(4)
        ->and(AttendanceRecord::query()->whereDate('day', '<', $lastMonday)->whereNull('approved_at')->count())->toBe(0)
        ->and(AttendanceRecord::query()->where('is_open', true)->count())->toBeGreaterThan(0)
        ->and(Shift::query()->whereNull('published_at')->count())->toBeGreaterThan(0);

    actingAs(User::query()->where('is_owner', true)->sole());

    foreach (['home', 'locations.index', 'staff.index', 'staff.create'] as $page) {
        $this->get(route($page))->assertOk();
    }

    foreach (Location::query()->get() as $location) {
        foreach (['attendance.today', 'rota.index', 'attendance.index', 'pay.index', 'pay-types.index', 'locations.edit', 'locations.history'] as $page) {
            $this->get(route($page, $location))->assertOk();
        }
    }
})->with(['2026-06-15 07:00', '2026-06-20 23:30', '2026-07-01 00:15', '2026-03-30 09:00', '2026-10-26 12:00', '2027-01-01 10:00']);

it('keeps what is already there and adds the test data only once', function () {
    $owner = User::factory()->create();
    $location = Location::query()->create(['name' => 'Mine', 'address' => '3 Mine Road', 'latitude' => 51.5, 'longitude' => -0.1]);

    artisan('db:seed', ['class' => 'DemoSeeder'])->assertSuccessful();
    $counts = [Staff::query()->count(), Shift::query()->count(), Location::query()->count()];
    artisan('db:seed', ['class' => 'DemoSeeder'])->expectsOutputToContain('already here')->assertSuccessful();

    expect([Staff::query()->count(), Shift::query()->count(), Location::query()->count()])->toBe($counts)
        ->and(User::query()->where('is_owner', true)->sole()->is($owner))->toBeTrue()
        ->and($location->fresh()?->name)->toBe('Mine');
});

it('refuses to add test data to the live copy', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => artisan('db:seed', ['class' => 'DemoSeeder', '--force' => true])->run())->toThrow(RuntimeException::class);
    expect(Staff::query()->count())->toBe(0);
});
