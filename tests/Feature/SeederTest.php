<?php

use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Attendance\AttendanceService;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

// A Monday morning, a Saturday night, just after midnight, and the weeks the clocks change.
it('adds test data for every part of the system, whatever the day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now));

    artisan('db:seed')->assertSuccessful();

    $lastMonday = CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY)->subWeek();
    $lastWeek = app(AttendanceService::class)->list($lastMonday, $lastMonday->addDays(6));

    expect($lastWeek->pluck('flags')->flatten(1)->pluck('value')->unique()->values()->all())->toEqualCanonicalizing([
        'early_start', 'late', 'left_early', 'finished_late', 'absent', 'missed_clock_out', 'break_not_recorded', 'unscheduled', 'location_not_confirmed',
    ])
        ->and(StaffRequest::query()->where('status', 'waiting')->count())->toBe(4)
        ->and(AttendanceRecord::query()->whereDate('day', '<', $lastMonday)->whereNull('approved_at')->count())->toBe(0)
        ->and(AttendanceRecord::query()->where('is_open', true)->count())->toBeGreaterThan(0)
        ->and(Shift::query()->whereNull('published_at')->count())->toBeGreaterThan(0);

    actingAs(User::query()->sole());

    foreach (['home', 'rota.index', 'attendance.index', 'pay.index', 'locations.index', 'pay-types.index', 'staff.index'] as $page) {
        $this->get(route($page))->assertOk();
    }
})->with(['2026-06-15 07:00', '2026-06-20 23:30', '2026-07-01 00:15', '2026-03-30 09:00', '2026-10-26 12:00', '2027-01-01 10:00']);

it('keeps what is already there and adds the test data only once', function () {
    $owner = User::factory()->create();
    $location = Location::query()->create(['name' => 'Mine', 'address' => '3 Mine Road', 'latitude' => 51.5, 'longitude' => -0.1]);

    artisan('db:seed')->assertSuccessful();
    $counts = [Staff::query()->count(), Shift::query()->count(), Location::query()->count()];
    artisan('db:seed')->expectsOutputToContain('already here')->assertSuccessful();

    expect([Staff::query()->count(), Shift::query()->count(), Location::query()->count()])->toBe($counts)
        ->and(User::query()->sole()->is($owner))->toBeTrue()
        ->and($location->fresh()?->name)->toBe('Mine');
});

it('refuses to add test data to the live copy', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => artisan('db:seed', ['--force' => true])->run())->toThrow(RuntimeException::class);
    expect(Staff::query()->count())->toBe(0);
});
