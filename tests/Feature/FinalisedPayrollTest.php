<?php

use App\Enums\RequestType;
use App\Models\AttendancePhoto;
use App\Models\AttendanceRecord;
use App\Models\FinalisedPayroll;
use App\Models\Location;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Pay\PayService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-06-02 12:00');
    [$this->high, $this->station] = [makeLocation(), makeLocation('Station Road')];
    $this->actingAs(User::factory()->create(['name' => 'Olive Owner']));
    $this->sam = makeStaff(payType: [hourly(1200), hourly(1200, location: $this->station)]);
    $this->may = approvedRecord($this->sam, '2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:00', '2027-05-04 17:00');
});

function finaliseMay(?Location $location = null): TestResponse
{
    return test()->post(route('pay.finalise', $location ?? test()->high), ['period' => 'month', 'date' => '2027-05-01']);
}

/** An unapproved record at a finalised location, which can only get there around the usual rules. */
function lockedRecord(): AttendanceRecord
{
    return makeRecord(makeShift(test()->sam, '2027-05-11 09:00', '2027-05-11 17:00'), '2027-05-11 08:50', '2027-05-11 17:00');
}

const LOCKED = 'Payroll for 1 May to 31 May 2027 is finalised. Undo that in Hours and pay first.';
const TIMES = ['clocked_in' => '2027-05-11T09:30', 'clocked_out' => '2027-05-11T17:00', 'breaks' => [], 'reason' => 'Checked'];

test('a finalised record can’t be reopened', function () {
    finaliseMay()->assertSessionHasNoErrors();

    $this->put(route('records.reopen', $this->may), ['reason' => 'Wrong'])->assertSessionHasErrors(['reason' => LOCKED]);
    expect($this->may->refresh()->approved_at)->not->toBeNull();
    $this->get(route('records.show', $this->may))->assertInertia(fn ($page) => $page->where('finalisedProblem', LOCKED));
});

test('no record in a finalised period can be changed, approved or moved away', function (string $route, array $input, string $field) {
    finaliseMay()->assertSessionHasNoErrors();
    $record = lockedRecord();
    $before = $record->fresh()->getAttributes();

    $this->put(route($route, $record), [...$input, 'location_id' => $this->station->id])->assertSessionHasErrors([$field => LOCKED]);
    expect($record->fresh()->getAttributes())->toBe($before);
})->with([
    'correct' => ['records.update', TIMES, 'clocked_in'],
    'move away' => ['records.move', ['reason' => 'Wrong place'], 'request'],
]);

test('an early start can’t be answered, nor the record approved, in a finalised period', function () {
    finaliseMay()->assertSessionHasNoErrors();
    $record = lockedRecord();

    $this->put(route('records.early-starts'), ['ids' => [$record->id], 'counts' => true])->assertSessionHasErrors(['request' => LOCKED]);
    expect($record->refresh()->counts_early_start)->toBeNull();

    $record->update(['counts_early_start' => false]);
    $this->put(route('records.approve', $record))->assertSessionHasErrors(['approve' => LOCKED]);
    expect($record->refresh()->approved_at)->toBeNull();
});

test('no record can be added or moved into a finalised period, but later days and other locations are free', function () {
    finaliseMay()->assertSessionHasNoErrors();
    $add = fn (Location $at, string $day = '2027-05-11') => $this->post(route('records.store', $at), [
        'staff_id' => $this->sam->id, 'clocked_in' => "{$day}T09:30", 'clocked_out' => "{$day}T17:00", 'breaks' => [], 'reason' => 'Forgot',
    ]);

    $add($this->high)->assertSessionHasErrors(['clocked_in' => LOCKED]);
    $add($this->high, '2027-06-01')->assertSessionHasNoErrors();
    $add($this->station)->assertSessionHasNoErrors();

    $record = $this->station->records()->sole();
    $this->put(route('records.move', [$this->station, $record]), ['location_id' => $this->high->id, 'reason' => 'Wrong place'])
        ->assertSessionHasErrors(['location_id' => 'High Street: '.LOCKED]);
    expect($record->refresh()->location_id)->toBe($this->station->id);
});

test('a forgotten clock-in can’t be accepted for a finalised day', function () {
    finaliseMay()->assertSessionHasNoErrors();
    makeShift($this->sam, '2027-05-12 09:00', '2027-05-12 17:00');
    $request = StaffRequest::query()->create(['staff_id' => $this->sam->id, 'location_id' => $this->high->id, 'type' => RequestType::ForgotClockIn, 'day' => '2027-05-12', 'time' => '09:00']);

    $this->put(route('requests.update', $request), ['decision' => 'accept', 'time' => '09:00'])->assertSessionHasErrors(['time' => LOCKED]);
    expect($this->high->records()->count())->toBe(1);
});

test('overtime and part-month salaries can’t change once finalised', function () {
    $morgan = makeStaff('Morgan Miles', manager(), startDate: '2027-05-10');
    workWeek($morgan, '2027-05-17');
    $overtime = fn (int $minutes) => $this->put(route('pay.overtime', $morgan), ['week' => '2027-05-17', 'minutes' => $minutes]);
    $partMonth = fn (string $amount) => $this->put(route('pay.part-month', $morgan), ['month' => '2027-05-01', 'amount' => $amount]);
    $overtime(120)->assertSessionHasNoErrors();
    $partMonth('1500')->assertSessionHasNoErrors();
    finaliseMay()->assertSessionHasNoErrors();

    $overtime(60)->assertSessionHasErrors(['minutes' => LOCKED]);
    $partMonth('1600')->assertSessionHasErrors(['amount' => LOCKED]);
});

test('pay can only change from a day after the last finalised one', function () {
    finaliseMay()->assertSessionHasNoErrors();
    $payType = $this->sam->payTypeOn(today(), $this->high->id);
    $problem = 'Payroll is finalised up to 31 May 2027. Choose a later day, or undo that in Hours and pay first.';
    $save = fn (array $changes) => $this->put(route('pay-types.update', $payType), [
        'name' => 'Hourly', 'kind' => 'hourly', 'hourly_rate' => '12', 'paid_break_minutes' => 0, 'starts_on' => '2027-06-02', 'paid_break_starts_on' => '2027-06-02', ...$changes,
    ]);
    $changeTo = fn (Location $location, string $day) => $this->post(route('staff.pay', $this->sam), ['pay_type_id' => hourly(1300, location: $location)->id, 'starts_on' => $day]);

    $save(['hourly_rate' => '13', 'starts_on' => '2027-05-31'])->assertSessionHasErrors(['starts_on' => $problem]);
    $save(['paid_break_minutes' => 30, 'paid_break_starts_on' => '2027-05-31'])->assertSessionHasErrors(['paid_break_starts_on' => $problem]);
    $changeTo($this->high, '2027-05-31')->assertSessionHasErrors(['starts_on' => $problem]);

    $changeTo($this->station, '2027-05-31')->assertSessionHasNoErrors();
    $save(['hourly_rate' => '13', 'paid_break_minutes' => 30, 'starts_on' => '2027-06-01', 'paid_break_starts_on' => '2027-06-01'])->assertSessionHasNoErrors();
    $changeTo($this->high, '2027-06-02')->assertSessionHasNoErrors();
    // Someone new can still be added with a start date before that.
    expect(makeStaff('Priya Patel', $payType->fresh(), startDate: '2027-01-01')->payHistory)->toHaveCount(1);
});

test('finalised totals and exports stay as they were paid', function () {
    $morgan = makeStaff('Morgan Miles', manager());
    finaliseMay()->assertSessionHasNoErrors();
    $paid = 9600 + 266667;
    // This makes May a part month, with no salary until an amount is entered. The staff page refuses it.
    $morgan->update(['start_date' => '2027-05-20']);
    expect(totalsFor('2027-05-01')['total_pence'])->toBe(9600);

    $this->get(route('pay.index', ['date' => '2027-05-01']))->assertInertia(fn ($page) => $page->where('total_pence', $paid)->has('warnings', 0)->where('finalised_on', '2027-06-02'));
    $sheets = readSpreadsheet($this->get(route('pay.export', ['date' => '2027-05-01']))->streamedContent());
    expect((float) end($sheets['Totals'])['J'])->toBe($paid / 100)->and($sheets)->not->toHaveKey('Left out');
});

test('payroll is finalised once, for one location', function () {
    finaliseMay()->assertSessionHasNoErrors();
    finaliseMay()->assertSessionHasErrors(['finalise' => 'This payroll is already finalised.']);

    expect(FinalisedPayroll::query()->sole()->location_id)->toBe($this->high->id);
    $this->get(route('pay.index', [$this->station, 'date' => '2027-05-01']))->assertInertia(fn ($page) => $page->where('finalised_on', null));
});

test('finalising can be undone with a reason, and then things can change again', function () {
    $undo = fn (string $reason) => $this->delete(route('pay.undo-finalise'), ['period' => 'month', 'date' => '2027-05-01', 'reason' => $reason]);
    $undo('Too early')->assertSessionHasErrors(['reason' => 'This payroll isn’t finalised.']);
    finaliseMay();
    $undo('')->assertSessionHasErrors('reason');
    expect(FinalisedPayroll::query()->count())->toBe(1);

    $undo('Sam was sent home')->assertSessionHasNoErrors();
    $this->put(route('records.reopen', $this->may), ['reason' => 'Sent home'])->assertSessionHasNoErrors();
    $this->put(route('records.update', $this->may), [...TIMES, 'clocked_in' => '2027-05-04T09:00', 'clocked_out' => '2027-05-04T13:00'])->assertSessionHasNoErrors();
    $this->put(route('records.approve', $this->may))->assertSessionHasNoErrors();
    finaliseMay()->assertSessionHasNoErrors();
    $this->get(route('pay.index', ['date' => '2027-05-01']))->assertInertia(fn ($page) => $page->where('total_pence', 4800));

    $this->get(route('locations.history'))->assertInertia(fn ($page) => $page
        ->has('entries', 3)
        ->where('entries.1.action', 'Payroll finalising undone')
        ->where('entries.1.by', 'Olive Owner')
        ->where('entries.1.details.0.new', '1 May 2027 to 31 May 2027'));
    $this->get(route('locations.history', $this->station))->assertInertia(fn ($page) => $page->has('entries', 0));
});

test('moving a record clears the overtime approval at both locations', function () {
    $morgan = makeStaff('Morgan Miles', [manager(), manager($this->station)]);
    workWeek($morgan, '2027-05-17');
    makeRecord($morgan, '2027-05-18 18:00', '2027-05-18 19:00', changes: ['location_id' => $this->station->id, 'approved_at' => now()]);
    $extra = makeRecord($morgan, '2027-05-23 09:00', '2027-05-23 10:00', changes: ['approved_at' => now()]);
    $pay = app(PayService::class);
    $monday = CarbonImmutable::parse('2027-05-17');
    $pay->approveOvertime($this->high, $morgan, $monday, 60);
    $pay->approveOvertime($this->station, $morgan, $monday, 0);
    $extra->update(['approved_at' => null]);

    $this->put(route('records.move', $extra), ['location_id' => $this->station->id, 'reason' => 'Wrong place'])->assertSessionHasNoErrors();
    expect($pay->weekOvertime($this->high, $morgan->fresh(), $monday)['approved_minutes'])->toBeNull()
        ->and($pay->weekOvertime($this->station, $morgan->fresh(), $monday)['approved_minutes'])->toBeNull();
});

test('finalising deletes photos of that location only', function () {
    Storage::fake('local');
    $there = makeRecord(makeShift($this->sam, '2027-05-05 09:00', '2027-05-05 17:00', ['location_id' => $this->station->id]), '2027-05-05 09:00', '2027-05-05 17:00');

    foreach ([$this->may, $there] as $record) {
        Storage::disk('local')->put("photos/{$record->id}.jpg", 'x');
        $record->photos()->create(['action' => 'clock_in', 'path' => "photos/{$record->id}.jpg", 'taken_at' => $record->clocked_in_at]);
    }

    finaliseMay()->assertSessionHasNoErrors();
    expect(AttendancePhoto::query()->sole()->attendance_record_id)->toBe($there->id)
        ->and(Storage::disk('local')->allFiles())->toBe(["photos/{$there->id}.jpg"]);
});

test('a part-month salary can be entered when only a week of that month is finalised', function () {
    $morgan = makeStaff('Morgan Miles', manager(), startDate: '2027-05-10');
    $this->post(route('pay.finalise'), ['period' => 'week', 'date' => '2027-05-03'])->assertSessionHasNoErrors();
    $enter = fn (string $amount) => $this->put(route('pay.part-month', $morgan), ['month' => '2027-05-01', 'amount' => $amount]);

    $enter('1500')->assertSessionHasNoErrors();
    finaliseMay()->assertSessionHasNoErrors();
    $enter('1600')->assertSessionHasErrors(['amount' => LOCKED]);
    expect(totalsFor('2027-05-01')['part_months'][0]['amount_pence'])->toBe(150000);
});

test('a start date can’t change what a finalised payroll paid', function (string $from, string $to, bool $isAllowed) {
    $morgan = makeStaff('Morgan Miles', manager(), startDate: $from);

    if ($morgan->start_date->isSameMonth('2027-05-01') && $morgan->start_date->day !== 1) {
        $this->put(route('pay.part-month', $morgan), ['month' => '2027-05-01', 'amount' => '1500'])->assertSessionHasNoErrors();
    }

    finaliseMay()->assertSessionHasNoErrors();
    $response = $this->put(route('staff.update', $morgan), ['name' => 'Morgan M', 'email' => $morgan->email, 'start_date' => $to, 'location_ids' => [$this->high->id]]);

    $isAllowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors(['start_date' => LOCKED]);
    $expected = $isAllowed ? $to : $from;
    expect($morgan->refresh()->start_date->toDateString())->toBe($expected)
        ->and($morgan->payHistory()->sole()->starts_on->toDateString())->toBe($expected);
})->with([
    'within it' => ['2027-05-10', '2027-05-20', false],
    'out of it' => ['2027-05-10', '2027-06-01', false],
    'into it' => ['2027-06-01', '2027-05-20', false],
    'across it' => ['2027-04-01', '2027-06-01', false],
    'after it' => ['2027-06-01', '2027-06-02', true],
    'before it' => ['2027-03-01', '2027-04-01', true],
]);

test('a start date that passes a later first day at another location is checked there too', function () {
    $morgan = makeStaff('Morgan Miles', manager(), startDate: '2027-04-01');
    $morgan->locations()->attach($this->station);
    $this->post(route('staff.pay', $morgan), ['pay_type_id' => manager($this->station)->id, 'starts_on' => '2027-05-10'])->assertSessionHasNoErrors();
    $this->put(route('pay.part-month', [$this->station, $morgan]), ['month' => '2027-05-01', 'amount' => '1500'])->assertSessionHasNoErrors();
    finaliseMay($this->station)->assertSessionHasNoErrors();
    $startOn = fn (string $day) => $this->put(route('staff.update', $morgan), ['name' => 'Morgan Miles', 'email' => $morgan->email, 'start_date' => $day, 'location_ids' => [$this->high->id, $this->station->id]]);

    $startOn('2027-05-20')->assertSessionHasErrors(['start_date' => LOCKED]);
    // Still before their first day there, so nothing there changes.
    $startOn('2027-05-05')->assertSessionHasNoErrors();
});

test('a finalised payroll keeps the currency it was paid in', function () {
    finaliseMay()->assertSessionHasNoErrors();
    $this->high->update(['currency' => 'EUR']);

    $currencyIn = fn (string $month) => [
        $this->get(route('pay.index', ['date' => $month]))->viewData('page')['props']['currency'],
        end(readSpreadsheet($this->get(route('pay.export', ['date' => $month]))->streamedContent())['Totals'][0]),
    ];
    expect($currencyIn('2027-05-01'))->toBe(['GBP', 'Total (GBP)'])->and($currencyIn('2027-06-01'))->toBe(['EUR', 'Total (EUR)']);

    // One from before the currency was kept has only the location's.
    $payroll = FinalisedPayroll::query()->sole();
    $payroll->update(['totals' => array_diff_key($payroll->totals, ['currency' => true])]);
    expect($currencyIn('2027-05-01'))->toBe(['EUR', 'Total (EUR)']);
});
