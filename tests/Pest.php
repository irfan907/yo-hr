<?php

use App\Enums\PayKind;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\PayType;
use App\Models\Shift;
use App\Models\Staff;
use App\Modules\Staff\StaffService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** The first location made is the one route() uses unless another is given. */
function makeLocation(string $name = 'High Street'): Location
{
    $location = Location::query()->create([
        'name' => $name,
        'address' => '1 High Street, London',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'clock_in_distance_metres' => 100,
    ]);
    URL::defaults(['location' => $location->id, ...URL::getDefaultParameters()]);

    return $location;
}

/**
 * @param  array<string, int>  $amounts  in pence and minutes; what the kind needs unless given
 */
function makePayType(PayKind $kind = PayKind::Hourly, int $paidBreakMinutes = 0, array $amounts = []): PayType
{
    $usual = ['hourly_rate_pence' => 1275, 'yearly_salary_pence' => 3200000, 'contracted_weekly_minutes' => 2400, 'overtime_rate_pence' => 1800];
    $payType = PayType::query()->create(['name' => fake()->unique()->words(3, true), 'kind' => $kind]);
    $payType->paidBreakRules()->create(['paid_break_minutes' => $paidBreakMinutes, 'starts_on' => '2026-01-01']);
    $payType->payRates()->create(['starts_on' => '2026-01-01', ...array_intersect_key($usual, array_flip($kind->amounts())), ...$amounts]);

    return $payType;
}

/** Hourly at £12.75 unless another pay type is given. */
function makeStaff(string $name = 'Sam Shaw', ?PayType $payType = null, ?Location $location = null, string $startDate = '2026-01-01'): Staff
{
    return app(StaffService::class)->add(
        ['name' => $name, 'email' => Str::slug($name, '.').'@example.com', 'start_date' => CarbonImmutable::parse($startDate)],
        [($location ?? Location::query()->first() ?? makeLocation())->id],
        $payType ?? makePayType(),
    );
}

function makeShift(Staff $staff, string $start = '2026-12-29 09:00', string $end = '2026-12-29 17:00', array $changes = []): Shift
{
    return Shift::query()->create([
        'staff_id' => $staff->id,
        'location_id' => $staff->locations->first()->id,
        'day' => substr($start, 0, 10),
        'starts_at' => $start,
        'ends_at' => $end,
        'planned_break_minutes' => 30,
        'published_at' => now(),
        ...$changes,
    ]);
}

/** One degree of latitude is about 111,195 metres. */
function clock(string $action, Staff $staff, int $metresAway = 0, array $changes = [], ?Location $at = null): TestResponse
{
    $location = $at ?? $staff->locations->first();

    return test()->actingAs($staff, 'staff')->postJson("/api/{$action}", [
        'latitude' => $location->latitude + $metresAway / 111195,
        'longitude' => $location->longitude,
        'accuracy' => 10,
        ...$changes,
    ]);
}

/**
 * A record made directly, for testing what the owner sees.
 *
 * @param  list<array{string, string}>  $breaks  start and end times
 */
function makeRecord(Shift|Staff $for, string $clockedIn, ?string $clockedOut, array $breaks = [], array $changes = []): AttendanceRecord
{
    $shift = $for instanceof Shift ? $for : null;
    $staff = $shift->staff ?? $for;
    $record = AttendanceRecord::query()->create([
        'staff_id' => $staff->id,
        'location_id' => $shift->location_id ?? $staff->locations->first()->id,
        'shift_id' => $shift?->id,
        'day' => $shift->day ?? substr($clockedIn, 0, 10),
        'is_open' => $clockedOut === null ? true : null,
        'clocked_in_at' => $clockedIn,
        'clocked_out_at' => $clockedOut,
        ...$changes,
    ]);

    foreach ($breaks as [$start, $end]) {
        $record->breaks()->create(['started_at' => $start, 'ended_at' => $end]);
    }

    return $record;
}
