<?php

use App\Enums\PayKind;
use App\Models\Location;
use App\Models\PayType;
use App\Models\Staff;
use App\Modules\Staff\StaffService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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

function makeLocation(string $name = 'High Street'): Location
{
    return Location::query()->create([
        'name' => $name,
        'address' => '1 High Street, London',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'clock_in_distance_metres' => 100,
    ]);
}

function makePayType(PayKind $kind = PayKind::Hourly, int $paidBreakMinutes = 0): PayType
{
    $payType = PayType::query()->create(['name' => fake()->unique()->words(3, true), 'kind' => $kind]);
    $payType->paidBreakRules()->create(['paid_break_minutes' => $paidBreakMinutes, 'starts_on' => '2026-01-01']);

    return $payType;
}

/**
 * @param  array<string, mixed>  $pay  amounts in pence and minutes; hourly at £12.75 unless given
 */
function makeStaff(string $name = 'Sam Shaw', array $pay = [], ?Location $location = null, string $startDate = '2026-01-01'): Staff
{
    return app(StaffService::class)->add(
        ['name' => $name, 'email' => Str::slug($name, '.').'@example.com', 'start_date' => CarbonImmutable::parse($startDate)],
        [($location ?? Location::query()->first() ?? makeLocation())->id],
        [
            'pay_type_id' => $pay['pay_type_id'] ?? makePayType()->id,
            'hourly_rate_pence' => $pay === [] ? 1275 : null,
            'yearly_salary_pence' => null,
            'contracted_weekly_minutes' => null,
            'overtime_rate_pence' => null,
            ...$pay,
        ],
    );
}
