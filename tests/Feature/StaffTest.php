<?php

use App\Enums\PayKind;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00');
    $this->actingAs(User::factory()->create());
});

function validStaff(array $changes = []): array
{
    return [
        'name' => 'Priya Patel',
        'email' => 'Priya@Example.com',
        'phone' => '07700 900123',
        'job_role' => 'Barista',
        'start_date' => '2026-12-28',
        'location_ids' => [(Location::first() ?? makeLocation())->id],
        'pay_type_id' => (PayType::first() ?? makePayType())->id,
        'hourly_rate' => '12.75',
        ...$changes,
    ];
}

function makeManager(): Staff
{
    return makeStaff('Morgan Miles', [
        'pay_type_id' => makePayType(PayKind::SalaryOvertime)->id,
        'yearly_salary_pence' => 3200000,
        'contracted_weekly_minutes' => 2400,
        'overtime_rate_pence' => 1800,
    ]);
}

function managerPay(Staff $manager, array $changes = []): array
{
    return [
        'pay_type_id' => $manager->payRates->first()->pay_type_id,
        'yearly_salary' => '32000',
        'contracted_hours' => '40',
        'overtime_rate' => '18',
        ...$changes,
    ];
}

test('guests cannot open staff or pay types', function (string $route) {
    auth()->logout();

    $this->get(route($route))->assertRedirect(route('login'));
})->with(['staff.index', 'staff.create', 'pay-types.index']);

test('the owner can add pay types with unpaid and paid breaks', function () {
    $this->post(route('pay-types.store'), ['name' => 'Unpaid', 'kind' => 'hourly', 'paid_break_minutes' => 0])->assertSessionHasNoErrors();
    $this->post(route('pay-types.store'), ['name' => 'Paid 30', 'kind' => 'hourly', 'paid_break_minutes' => 30])->assertSessionHasNoErrors();

    expect(PayType::firstWhere('name', 'Unpaid')->paidBreakMinutesOn(today()))->toBe(0)
        ->and(PayType::firstWhere('name', 'Paid 30')->paidBreakMinutesOn(today()))->toBe(30);
});

test('new paid break minutes leave earlier shifts on the old amount', function () {
    $payType = makePayType(paidBreakMinutes: 30);

    $this->put(route('pay-types.update', $payType), [
        'name' => 'Renamed', 'kind' => 'hourly', 'paid_break_minutes' => 20, 'paid_break_starts_on' => '2027-01-06',
    ])->assertSessionHasNoErrors();

    $payType = $payType->fresh();
    expect($payType->name)->toBe('Renamed')
        ->and($payType->paidBreakMinutesOn(CarbonImmutable::parse('2027-01-05')))->toBe(30)
        ->and($payType->paidBreakMinutesOn(CarbonImmutable::parse('2027-01-06')))->toBe(20)
        ->and(ChangeLog::where('action', 'paid break changed')->sole()->old_values)->toBe(['paid_break_minutes' => 30]);

    $this->get(route('pay-types.index'))->assertInertia(fn (Assert $page) => $page
        ->where('payTypes.0.paid_break_minutes', 30)
        ->where('payTypes.0.paid_break_rules.1', ['starts_on' => '2027-01-06', 'paid_break_minutes' => 20]));
});

test('the kind of a pay type cannot change once assigned', function () {
    $payType = makePayType();
    $change = ['name' => 'Type', 'kind' => 'fixed_salary', 'paid_break_minutes' => 0, 'paid_break_starts_on' => '2026-12-28'];

    makeStaff(pay: ['pay_type_id' => $payType->id, 'hourly_rate_pence' => 1200]);
    $this->put(route('pay-types.update', $payType), $change)->assertSessionHasErrors('kind');
    expect($payType->fresh()->kind)->toBe(PayKind::Hourly);

    $unused = makePayType();
    $this->put(route('pay-types.update', $unused), $change)->assertSessionHasNoErrors();
    expect($unused->fresh()->kind)->toBe(PayKind::FixedSalary);
});

test('a pay type in use cannot be deactivated and says who uses it', function () {
    $payType = makePayType();
    $staff = makeStaff('Sam Shaw', ['pay_type_id' => $payType->id, 'hourly_rate_pence' => 1200]);

    $this->patch(route('pay-types.status', $payType), ['is_active' => '0'])
        ->assertSessionHasErrors(['is_active' => 'This pay type is in use by Sam Shaw. Move them to another pay type first.']);
    expect($payType->fresh()->is_active)->toBeTrue();

    $staff->update(['is_active' => false]);
    $this->patch(route('pay-types.status', $payType), ['is_active' => '0'])->assertSessionHasNoErrors();
    expect($payType->fresh()->is_active)->toBeFalse();
});

test('the owner can add staff with their pay in pence', function () {
    $this->post(route('staff.store'), validStaff())->assertSessionHasNoErrors();

    $staff = Staff::sole();
    expect($staff->email)->toBe('priya@example.com')
        ->and($staff->locations)->toHaveCount(1)
        ->and($staff->payRateOn(today())->hourly_rate_pence)->toBe(1275);
});

test('a manager needs a salary, contracted hours and an overtime rate', function () {
    $payType = makePayType(PayKind::SalaryOvertime);

    $this->post(route('staff.store'), validStaff(['pay_type_id' => $payType->id]))
        ->assertSessionHasErrors(['yearly_salary', 'contracted_hours', 'overtime_rate'])
        ->assertSessionDoesntHaveErrors('hourly_rate');

    $this->post(route('staff.store'), validStaff([
        'pay_type_id' => $payType->id, 'yearly_salary' => '32000', 'contracted_hours' => '37.5', 'overtime_rate' => '18',
    ]))->assertSessionHasNoErrors();

    expect(PayRate::sole()->only(PayRate::PAY_FIELDS))->toBe([
        'pay_type_id' => $payType->id,
        'hourly_rate_pence' => null,
        'yearly_salary_pence' => 3200000,
        'contracted_weekly_minutes' => 2250,
        'overtime_rate_pence' => 1800,
    ]);
});

test('wrong staff details are refused', function (string $field, mixed $value) {
    makeStaff('Taken Name');

    $this->post(route('staff.store'), validStaff([$field => $value]))->assertSessionHasErrors($field);
    expect(Staff::count())->toBe(1);
})->with([
    'email already used' => ['email', 'Taken.Name@example.com'],
    'no location' => ['location_ids', []],
    'missing rate' => ['hourly_rate', ''],
    'zero rate' => ['hourly_rate', '0'],
    'part of a penny' => ['hourly_rate', '12.755'],
    'no start date' => ['start_date', ''],
]);

test('inactive locations and pay types cannot be given to new staff', function () {
    $location = makeLocation('Closed');
    $location->update(['is_active' => false]);
    $payType = makePayType();
    $payType->update(['is_active' => false]);

    $this->post(route('staff.store'), validStaff(['location_ids' => [$location->id], 'pay_type_id' => makePayType()->id]))->assertSessionHasErrors('location_ids');
    $this->post(route('staff.store'), validStaff(['location_ids' => [makeLocation()->id], 'pay_type_id' => $payType->id]))->assertSessionHasErrors('pay_type_id');
});

test('a future rate keeps the old one until it starts, and both are in the history', function () {
    $staff = makeStaff();
    $payTypeId = $staff->payRates->first()->pay_type_id;

    $this->post(route('staff.pay', $staff), ['pay_type_id' => $payTypeId, 'hourly_rate' => '13.50', 'starts_on' => '2027-01-06'])
        ->assertSessionHasNoErrors();

    $staff = $staff->fresh();
    expect($staff->payRateOn(CarbonImmutable::parse('2027-01-05'))->hourly_rate_pence)->toBe(1275)
        ->and($staff->payRateOn(CarbonImmutable::parse('2027-01-06'))->hourly_rate_pence)->toBe(1350);

    $log = ChangeLog::latest('id')->first();
    expect($log->user_id)->toBe(auth()->id())
        ->and($log->old_values['hourly_rate_pence'])->toBe(1275)
        ->and($log->new_values['hourly_rate_pence'])->toBe(1350);

    $this->get(route('staff.edit', $staff))->assertInertia(fn (Assert $page) => $page
        ->has('staff.pay_history', 2)
        ->where('staff.pay_history.0.hourly_rate_pence', 1350)
        ->where('staff.pay_history.1.hourly_rate_pence', 1275));
});

test('salary, contracted hours and overtime rates only change on their allowed days', function (array $change, string $startsOn, bool $isAllowed) {
    $manager = makeManager();

    $response = $this->post(route('staff.pay', $manager), managerPay($manager, [...$change, 'starts_on' => $startsOn]));

    $isAllowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('starts_on');
    expect($manager->payRates()->count())->toBe($isAllowed ? 2 : 1);
})->with([
    'salary on the 1st' => [['yearly_salary' => '33000'], '2027-01-01', true],
    'salary on another day' => [['yearly_salary' => '33000'], '2027-01-04', false],
    'overtime rate on a Monday' => [['overtime_rate' => '19'], '2027-01-04', true],
    'overtime rate on another day' => [['overtime_rate' => '19'], '2027-01-01', false],
    'contracted hours on a Monday' => [['contracted_hours' => '38'], '2027-01-04', true],
    'contracted hours on another day' => [['contracted_hours' => '38'], '2027-01-05', false],
    'both on the 1st, not a Monday' => [['yearly_salary' => '33000', 'overtime_rate' => '19'], '2027-01-01', false],
    'both on a Monday the 1st' => [['yearly_salary' => '33000', 'overtime_rate' => '19'], '2027-02-01', true],
]);

test('a new pay type starts on the 1st of a month', function () {
    $staff = makeStaff();
    $salary = ['pay_type_id' => makePayType(PayKind::FixedSalary)->id, 'yearly_salary' => '30000'];

    $this->post(route('staff.pay', $staff), [...$salary, 'starts_on' => '2027-01-04'])->assertSessionHasErrors('starts_on');
    $this->post(route('staff.pay', $staff), [...$salary, 'starts_on' => '2027-02-01'])->assertSessionHasNoErrors();
});

test('using the same start date corrects that line and logs the old value', function () {
    $staff = makeStaff();
    $payTypeId = $staff->payRates->first()->pay_type_id;

    $this->post(route('staff.pay', $staff), ['pay_type_id' => $payTypeId, 'hourly_rate' => '12.85', 'starts_on' => '2026-01-01'])->assertSessionHasNoErrors();

    expect($staff->payRates()->sole()->hourly_rate_pence)->toBe(1285)
        ->and(ChangeLog::firstWhere('action', 'pay corrected')->old_values['hourly_rate_pence'])->toBe(1275);
});

test('a change before a planned one lasts until that amount changes again', function () {
    $manager = makeManager();
    $this->post(route('staff.pay', $manager), managerPay($manager, ['yearly_salary' => '34000', 'starts_on' => '2027-02-01']));
    $this->post(route('staff.pay', $manager), managerPay($manager, ['overtime_rate' => '20', 'starts_on' => '2027-01-04']))->assertSessionHasNoErrors();

    $february = $manager->fresh()->payRateOn(CarbonImmutable::parse('2027-02-01'));
    expect($february->yearly_salary_pence)->toBe(3400000)
        ->and($february->overtime_rate_pence)->toBe(2000);
});

test('staff can be searched and filtered', function () {
    $station = makeLocation('Station Road');
    makeStaff('Sam Shaw', location: makeLocation());
    makeStaff('Priya Patel', location: $station);
    makeStaff('Old Colleague', location: $station)->update(['is_active' => false]);

    $names = fn (array $filters) => collect($this->get(route('staff.index', $filters))->inertiaProps('staff'))->pluck('name')->all();

    expect($names([]))->toBe(['Priya Patel', 'Sam Shaw'])
        ->and($names(['search' => 'sam']))->toBe(['Sam Shaw'])
        ->and($names(['location' => $station->id]))->toBe(['Priya Patel'])
        ->and($names(['status' => 'inactive']))->toBe(['Old Colleague']);
});

test('deactivating someone keeps their record', function () {
    $staff = makeStaff();

    $this->patch(route('staff.status', $staff), ['is_active' => '0'])->assertSessionHasNoErrors();
    expect($staff->refresh()->is_active)->toBeFalse()
        ->and($staff->left_on->toDateString())->toBe('2026-12-28')
        ->and($staff->payRates()->count())->toBe(1);

    $this->patch(route('staff.status', $staff), ['is_active' => '1']);
    expect($staff->refresh()->is_active)->toBeTrue()
        ->and($staff->left_on)->toBeNull();
});
