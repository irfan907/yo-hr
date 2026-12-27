<?php

use App\Enums\PayKind;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Staff\StaffLoginService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        ...$changes,
    ];
}

/** What the pay type form sends. */
function payTypeInput(array $changes = []): array
{
    return ['name' => 'Type', 'kind' => 'hourly', 'hourly_rate' => '12.75', 'paid_break_minutes' => 0, 'starts_on' => '2026-12-28', 'paid_break_starts_on' => '2026-12-28', ...$changes];
}

function managerInput(array $changes = []): array
{
    return payTypeInput(['kind' => 'salary_overtime', 'yearly_salary' => '32000', 'contracted_hours' => '40', 'overtime_rate' => '18', ...$changes]);
}

test('guests cannot open staff or pay types', function (string $route) {
    auth()->logout();

    $this->get(route($route))->assertRedirect(route('login'));
})->with(['staff.index', 'staff.create', 'pay-types.index']);

test('the owner can add pay types with unpaid and paid breaks', function () {
    $this->post(route('pay-types.store'), payTypeInput(['name' => 'Unpaid']))->assertSessionHasNoErrors();
    $this->post(route('pay-types.store'), payTypeInput(['name' => 'Paid 30', 'paid_break_minutes' => 30]))->assertSessionHasNoErrors();

    expect(PayType::firstWhere('name', 'Unpaid')->paidBreakMinutesOn(today()))->toBe(0)
        ->and(PayType::firstWhere('name', 'Paid 30')->paidBreakMinutesOn(today()))->toBe(30);
});

test('new paid break minutes leave earlier shifts on the old amount', function () {
    $payType = makePayType(paidBreakMinutes: 30);

    $this->put(route('pay-types.update', $payType), payTypeInput(['name' => 'Renamed', 'paid_break_minutes' => 20, 'paid_break_starts_on' => '2027-01-06']))->assertSessionHasNoErrors();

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
    $change = payTypeInput(['kind' => 'fixed_salary', 'yearly_salary' => '30000']);

    makeStaff(payType: $payType);
    $this->put(route('pay-types.update', $payType), $change)->assertSessionHasErrors('kind');
    expect($payType->fresh()->kind)->toBe(PayKind::Hourly);

    $unused = makePayType();
    $this->put(route('pay-types.update', $unused), $change)->assertSessionHasNoErrors();
    expect($unused->fresh()->kind)->toBe(PayKind::FixedSalary)
        ->and($unused->payRates()->sole()->only(['hourly_rate_pence', 'yearly_salary_pence']))->toBe(['hourly_rate_pence' => null, 'yearly_salary_pence' => 3000000]);
});

test('a pay type in use cannot be deactivated and says who uses it', function () {
    $payType = makePayType();
    $staff = makeStaff('Sam Shaw', $payType);

    $this->patch(route('pay-types.status', $payType), ['is_active' => '0'])
        ->assertSessionHasErrors(['is_active' => 'This pay type is in use by Sam Shaw. Move them to another pay type first.']);
    expect($payType->fresh()->is_active)->toBeTrue();

    $staff->update(['is_active' => false]);
    $this->patch(route('pay-types.status', $payType), ['is_active' => '0'])->assertSessionHasNoErrors();
    expect($payType->fresh()->is_active)->toBeFalse();
});

test('new staff are paid what their pay type says', function () {
    $this->post(route('staff.store'), validStaff())->assertSessionHasNoErrors();

    $staff = Staff::sole();
    expect($staff->email)->toBe('priya@example.com')
        ->and($staff->locations)->toHaveCount(1)
        ->and($staff->payRateOn(today())->hourly_rate_pence)->toBe(1275);
});

test('a pay type needs the amounts of its kind, saved in pence and minutes', function () {
    $this->post(route('pay-types.store'), payTypeInput(['kind' => 'salary_overtime']))
        ->assertSessionHasErrors(['yearly_salary', 'contracted_hours', 'overtime_rate'])
        ->assertSessionDoesntHaveErrors('hourly_rate');
    expect(PayType::count())->toBe(0);

    $this->post(route('pay-types.store'), managerInput(['contracted_hours' => '37.5']))->assertSessionHasNoErrors();
    expect(PayRate::sole()->only(PayRate::AMOUNTS))->toBe([
        'hourly_rate_pence' => null,
        'yearly_salary_pence' => 3200000,
        'contracted_weekly_minutes' => 2250,
        'overtime_rate_pence' => 1800,
    ]);
});

test('wrong hourly rates are refused', function (string $rate) {
    $this->post(route('pay-types.store'), payTypeInput(['hourly_rate' => $rate]))->assertSessionHasErrors('hourly_rate');
})->with(['missing' => '', 'zero' => '0', 'part of a penny' => '12.755']);

test('wrong staff details are refused', function (string $field, mixed $value) {
    makeStaff('Taken Name');

    $this->post(route('staff.store'), validStaff([$field => $value]))->assertSessionHasErrors($field);
    expect(Staff::count())->toBe(1);
})->with([
    'email already used' => ['email', 'Taken.Name@example.com'],
    'no location' => ['location_ids', []],
    'no start date' => ['start_date', ''],
    'no pay type' => ['pay_type_id', ''],
    'short PIN' => ['pin', '123'],
    'PIN with letters' => ['pin', '12345a'],
]);

test('inactive locations and pay types cannot be given to new staff', function () {
    $location = makeLocation('Closed');
    $location->update(['is_active' => false]);
    $payType = makePayType();
    $payType->update(['is_active' => false]);

    $this->post(route('staff.store'), validStaff(['location_ids' => [$location->id], 'pay_type_id' => makePayType()->id]))->assertSessionHasErrors('location_ids');
    $this->post(route('staff.store'), validStaff(['location_ids' => [makeLocation()->id], 'pay_type_id' => $payType->id]))->assertSessionHasErrors('pay_type_id');
});

test('a new rate is for everyone on the pay type, and earlier shifts keep the old one', function () {
    $payType = makePayType();
    $people = [makeStaff('Sam Shaw', $payType), makeStaff('Priya Patel', $payType)];

    $this->put(route('pay-types.update', $payType), payTypeInput(['hourly_rate' => '13.50', 'starts_on' => '2027-01-06']))->assertSessionHasNoErrors();

    foreach ($people as $person) {
        expect($person->fresh()->payRateOn(CarbonImmutable::parse('2027-01-05'))->hourly_rate_pence)->toBe(1275)
            ->and($person->fresh()->payRateOn(CarbonImmutable::parse('2027-01-06'))->hourly_rate_pence)->toBe(1350);
    }

    $log = ChangeLog::firstWhere('action', 'pay changed');
    expect($log->user_id)->toBe(auth()->id())
        ->and($log->old_values['hourly_rate_pence'])->toBe(1275)
        ->and($log->new_values['hourly_rate_pence'])->toBe(1350);

    $this->get(route('pay-types.index'))->assertInertia(fn (Assert $page) => $page
        ->where('payTypes.0.rate.hourly_rate_pence', 1275)
        ->where('payTypes.0.rates.1.hourly_rate_pence', 1350)
        ->where('payTypes.0.rates.1.starts_on', '2027-01-06'));
});

test('saving a pay type without changing its amounts adds no history', function () {
    $payType = makePayType();
    makeStaff(payType: $payType);

    $this->put(route('pay-types.update', $payType), payTypeInput(['name' => 'New name']))->assertSessionHasNoErrors();
    expect($payType->fresh()->name)->toBe('New name')->and($payType->payRates()->count())->toBe(1);
});

test('salary, contracted hours and overtime rates only change on their allowed days', function (array $change, string $startsOn, bool $isAllowed) {
    $payType = makePayType(PayKind::SalaryOvertime);
    makeStaff(payType: $payType);

    $response = $this->put(route('pay-types.update', $payType), managerInput([...$change, 'starts_on' => $startsOn]));

    $isAllowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('starts_on');
    expect($payType->payRates()->count())->toBe($isAllowed ? 2 : 1);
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

test('someone changes to or from a salary on the 1st of a month, and between hourly pay types on any day', function () {
    $staff = makeStaff();
    $salary = makePayType(PayKind::FixedSalary);
    $hourly = makePayType(amounts: ['hourly_rate_pence' => 1400]);
    $change = fn (PayType $to, string $startsOn) => $this->post(route('staff.pay', $staff), ['pay_type_id' => $to->id, 'starts_on' => $startsOn]);

    $change($salary, '2027-01-04')->assertSessionHasErrors('starts_on');
    $change($hourly, '2027-01-06')->assertSessionHasNoErrors();
    $change($hourly, '2027-01-20')->assertSessionHasErrors('starts_on');
    $change($salary, '2027-02-01')->assertSessionHasNoErrors();
    // The hourly change after it would then be from a salary, partway through a month.
    $change($salary, '2026-01-01')->assertSessionHasErrors('starts_on');

    $staff = $staff->fresh();
    expect($staff->payRateOn(CarbonImmutable::parse('2027-01-05'))->hourly_rate_pence)->toBe(1275)
        ->and($staff->payRateOn(CarbonImmutable::parse('2027-01-06'))->hourly_rate_pence)->toBe(1400)
        ->and($staff->payRateOn(CarbonImmutable::parse('2027-02-01'))->yearly_salary_pence)->toBe(3200000);

    $this->get(route('staff.edit', $staff))->assertInertia(fn (Assert $page) => $page
        ->has('staff.pay_history', 3)
        ->where('staff.pay_history.0.rate.yearly_salary_pence', 3200000)
        ->where('staff.pay_history.2.is_current', true)
        ->where('staff.pay_history.2.rate.hourly_rate_pence', 1275));
});

test('a pay type without amounts cannot be given to anyone', function () {
    $payType = makePayType();
    $payType->payRates()->delete();

    $this->post(route('staff.store'), validStaff(['pay_type_id' => $payType->id]))->assertSessionHasErrors('pay_type_id');
});

test('using the same start date corrects that line and logs the old value', function () {
    $payType = makePayType();
    $staff = makeStaff(payType: $payType);

    $this->put(route('pay-types.update', $payType), payTypeInput(['hourly_rate' => '12.85', 'starts_on' => '2026-01-01']))->assertSessionHasNoErrors();
    expect($payType->payRates()->sole()->hourly_rate_pence)->toBe(1285)
        ->and(ChangeLog::firstWhere('action', 'pay corrected')->old_values['hourly_rate_pence'])->toBe(1275);

    $other = makePayType();
    $this->post(route('staff.pay', $staff), ['pay_type_id' => $other->id, 'starts_on' => '2026-01-01'])->assertSessionHasNoErrors();
    expect($staff->payHistory()->sole()->pay_type_id)->toBe($other->id)
        ->and(ChangeLog::firstWhere('action', 'pay type corrected')->old_values)->toBe(['pay_type' => 'Type']);
});

test('a change before a planned one lasts until that amount changes again', function () {
    $payType = makePayType(PayKind::SalaryOvertime);
    makeStaff(payType: $payType);
    $this->put(route('pay-types.update', $payType), managerInput(['yearly_salary' => '34000', 'starts_on' => '2027-02-01']));
    $this->put(route('pay-types.update', $payType), managerInput(['overtime_rate' => '20', 'starts_on' => '2027-01-04']))->assertSessionHasNoErrors();

    $february = $payType->fresh()->rateOn(CarbonImmutable::parse('2027-02-01'));
    expect($february->yearly_salary_pence)->toBe(3400000)
        ->and($february->overtime_rate_pence)->toBe(2000);
});

test('the owner can choose the PIN of new staff, and nobody else can have it', function () {
    $this->post(route('staff.store'), validStaff(['pin' => '012345']))->assertSessionHasNoErrors()->assertInertiaFlash('kioskPin', '012345');
    $priya = Staff::sole();
    expect(app(StaffLoginService::class)->findByPin('012345')->is($priya))->toBeTrue();

    $this->post(route('staff.store'), validStaff(['email' => 'other@example.com', 'pin' => '012345']))->assertSessionHasErrors('pin');
    expect(Staff::count())->toBe(1);

    $this->post(route('staff.store'), validStaff(['email' => 'other@example.com']))->assertSessionHasNoErrors();
    $other = Staff::firstWhere('email', 'other@example.com');
    expect($other->kiosk_pin_hash)->toBeNull();

    $this->post(route('staff.pin.store', $other), ['pin' => '012345'])->assertSessionHasErrors('pin');
    $this->post(route('staff.pin.store', $other), ['pin' => '555123'])->assertSessionHasNoErrors();
    // Saving the same PIN again is fine, and no PIN means a random one.
    $this->post(route('staff.pin.store', $other), ['pin' => '555123'])->assertSessionHasNoErrors();
    $this->post(route('staff.pin.store', $other))->assertSessionHasNoErrors();
    expect(app(StaffLoginService::class)->findByPin('555123'))->toBeNull()->and($other->fresh()->kiosk_pin_hash)->not->toBeNull();
});

test('moving pay onto pay types keeps everyone’s pay on every day', function () {
    [$sam, $priya, $casey] = [makeStaff('Sam Shaw'), makeStaff('Priya Patel'), makeStaff('Casey Brown')];
    $payType = makePayType(paidBreakMinutes: 20);
    $payType->update(['name' => 'Hourly']);
    $manager = makePayType(PayKind::SalaryOvertime);

    // Put the tables back as they were before.
    Schema::drop('staff_pay_types');
    Schema::drop('pay_rates');
    Schema::create('pay_rates', function (Blueprint $table) {
        $table->id();
        $table->foreignId('staff_id');
        $table->foreignId('pay_type_id');
        $table->date('starts_on');
        array_map(fn (string $amount) => $table->unsignedInteger($amount)->nullable(), PayRate::AMOUNTS);
        $table->timestamps();
    });
    $old = fn (Staff $staff, PayType $payType, string $startsOn, array $amounts) => DB::table('pay_rates')->insert(['staff_id' => $staff->id, 'pay_type_id' => $payType->id, 'starts_on' => "{$startsOn} 00:00:00", ...$amounts]);
    $old($sam, $payType, '2026-02-01', ['hourly_rate_pence' => 1250]);
    $old($priya, $payType, '2026-01-01', ['hourly_rate_pence' => 1250]);
    $old($casey, $payType, '2026-01-01', ['hourly_rate_pence' => 1250]);
    $old($casey, $payType, '2026-03-10', ['hourly_rate_pence' => 1300]);
    $old($casey, $manager, '2026-05-01', ['yearly_salary_pence' => 3000000, 'contracted_weekly_minutes' => 2400, 'overtime_rate_pence' => 1800]);

    (require database_path('migrations/2026_12_27_000016_move_pay_amounts_to_pay_types.php'))->up();

    $hourlyOn = fn (Staff $staff, string $day) => $staff->fresh()->payRateOn(CarbonImmutable::parse($day))->hourly_rate_pence;
    expect($hourlyOn($sam, '2026-06-01'))->toBe(1250)
        ->and($hourlyOn($priya, '2026-01-01'))->toBe(1250)
        ->and($hourlyOn($casey, '2026-03-09'))->toBe(1250)
        ->and($hourlyOn($casey, '2026-03-10'))->toBe(1300)
        ->and($casey->fresh()->payRateOn(CarbonImmutable::parse('2026-05-01'))->yearly_salary_pence)->toBe(3000000)
        ->and($casey->payHistory()->count())->toBe(2)
        ->and($casey->fresh()->payTypeOn(CarbonImmutable::parse('2026-03-10'))->name)->toBe('Hourly (13.00)')
        ->and($casey->fresh()->payTypeOn(CarbonImmutable::parse('2026-03-10'))->paidBreakMinutesOn(today()))->toBe(20)
        ->and($payType->fresh()->name)->toBe('Hourly (12.50)')
        ->and($sam->fresh()->payTypeOn(today())->id)->toBe($payType->id)
        ->and($manager->fresh()->name)->toBe($manager->name);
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
        ->and($staff->payHistory()->count())->toBe(1);

    $this->patch(route('staff.status', $staff), ['is_active' => '1']);
    expect($staff->refresh()->is_active)->toBeTrue()
        ->and($staff->left_on)->toBeNull();
});
