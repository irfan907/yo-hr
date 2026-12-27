<?php

use App\Enums\Currency;
use App\Enums\PayKind;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Pay\PayService;
use App\Modules\Staff\StaffService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo('2027-06-01 12:00');
    [$this->high, $this->station] = [makeLocation(), makeLocation('Station Road')];
    $this->actingAs(User::factory()->create());
});

/** Eight hours with a half-hour break. */
function workDay(Staff $staff, string $day, ?int $locationId = null): void
{
    $shift = makeShift($staff, "{$day} 09:00", "{$day} 17:00", $locationId ? ['location_id' => $locationId] : []);
    makeRecord($shift, "{$day} 09:00", "{$day} 17:00", [["{$day} 12:00", "{$day} 12:30"]], ['approved_at' => now()]);
}

test('someone at two locations has two payrolls, each with its own rate and paid break', function () {
    $sam = makeStaff(payType: [hourly(1200), hourly(1500, 30, $this->station)]);
    workDay($sam, '2027-05-04');
    workDay($sam, '2027-05-05', $this->station->id);

    [$here, $there] = [totalsFor('2027-05-01'), totalsFor('2027-05-01', location: $this->station)];
    expect($here['rows'])->toHaveCount(1)
        ->and($here['rows'][0])->toMatchArray(['counted_minutes' => 450, 'total_pence' => 9000])
        ->and($there['rows'])->toHaveCount(1)
        ->and($there['rows'][0])->toMatchArray(['counted_minutes' => 480, 'total_pence' => 12000]);

    $this->get(route('pay.index', [$this->station, 'date' => '2027-05-01']))->assertInertia(fn ($page) => $page->where('total_pence', 12000));
});

test('overtime is worked out and approved separately, and My hours adds it together', function () {
    $morgan = makeStaff('Morgan Miles', [
        makePayType(PayKind::SalaryOvertime, amounts: ['contracted_weekly_minutes' => 420]),
        makePayType(PayKind::SalaryOvertime, amounts: ['contracted_weekly_minutes' => 390], location: $this->station),
    ]);
    workDay($morgan, '2027-05-04');
    workDay($morgan, '2027-05-05', $this->station->id);
    $approve = fn ($location, int $minutes) => $this->put(route('pay.overtime', [$location, $morgan]), ['week' => '2027-05-03', 'minutes' => $minutes]);
    $hours = function () use ($morgan) {
        $overtime = $this->actingAs($morgan, 'staff')->getJson('/api/hours?week=2027-05-03')->json('overtime');
        auth()->shouldUse('web');

        return $overtime;
    };

    $approve($this->high, 31)->assertSessionHasErrors('minutes');
    $approve($this->high, 30)->assertSessionHasNoErrors();
    expect($hours())->toBe(['minutes' => 90, 'approved_minutes' => null, 'status' => 'Waiting'])
        ->and(app(PayService::class)->weekOvertime($this->station, $morgan, CarbonImmutable::parse('2027-05-03')))->toMatchArray(['worked_minutes' => 60, 'approved_minutes' => null]);

    $approve($this->station, 20)->assertSessionHasNoErrors();
    $locations = $this->actingAs($morgan, 'staff')->getJson('/api/hours?week=2027-05-03')->json('locations');
    auth()->shouldUse('web');
    expect(array_column($locations, 'overtime', 'name'))->toBe([
        $this->high->name => ['minutes' => 30, 'approved_minutes' => 30, 'status' => 'Approved'],
        'Station Road' => ['minutes' => 60, 'approved_minutes' => 20, 'status' => 'Partly approved'],
    ])->and(array_column($locations, 'counted_minutes'))->toBe([450, 450]);
    expect($hours())->toBe(['minutes' => 90, 'approved_minutes' => 50, 'status' => 'Partly approved'])
        ->and(totalsFor('2027-05-01')['rows'][0]['overtime_minutes'])->toBe(30)
        ->and(totalsFor('2027-05-01', location: $this->station)['rows'][0]['overtime_minutes'])->toBe(20);
});

test('hours at a location without a pay type are left out, and stop payroll being finalised', function () {
    $sam = makeStaff();
    $sam->locations()->attach($this->station);
    workDay($sam, '2027-05-05', $this->station->id);

    $totals = totalsFor('2027-05-01', location: $this->station);
    expect($totals['rows'])->toBe([])->and(array_column($totals['warnings'], 'message'))->toBe(['Wed 5 May: no pay type at this location']);
    $this->post(route('pay.finalise', $this->station), ['period' => 'month', 'date' => '2027-05-01'])->assertSessionHasErrors('finalise');

    app(StaffService::class)->changePayType($sam->fresh(), hourly(1000, location: $this->station), CarbonImmutable::parse('2027-05-01'));
    $this->post(route('pay.finalise', $this->station), ['period' => 'month', 'date' => '2027-05-01'])->assertSessionHasNoErrors();
});

test('a salary at a second location starts when they join it, not on their first day anywhere', function () {
    $morgan = makeStaff('Morgan Miles');
    $morgan->locations()->attach($this->station);
    app(StaffService::class)->changePayType($morgan, makePayType(PayKind::FixedSalary, location: $this->station), CarbonImmutable::parse('2027-04-12'));

    expect(totalsFor('2027-03-01', location: $this->station)['rows'])->toBe([])
        ->and(totalsFor('2027-04-01', location: $this->station)['part_months'][0])->toMatchArray(['reason' => 'Started 12 Apr', 'amount_pence' => null])
        ->and(totalsFor('2027-05-01', location: $this->station)['total_pence'])->toBe(266667)
        ->and(totalsFor('2027-05-01')['total_pence'])->toBe(0);

    $this->put(route('pay.part-month', [$this->station, $morgan]), ['month' => '2027-04-01', 'amount' => '1500'])->assertSessionHasNoErrors();
    expect(totalsFor('2027-04-01', location: $this->station)['total_pence'])->toBe(150000);
});

test('a salary stops when someone is taken off that location only', function () {
    $this->travelTo('2027-04-14 12:00');
    $morgan = makeStaff('Morgan Miles', [makePayType(PayKind::FixedSalary), makePayType(PayKind::FixedSalary, location: $this->station)]);
    app(StaffService::class)->update($morgan, [], [$this->high->id]);

    expect(totalsFor('2027-03-01', location: $this->station)['total_pence'])->toBe(266667)
        ->and(totalsFor('2027-04-01', location: $this->station)['part_months'][0]['reason'])->toBe('Stopped working here 14 Apr')
        ->and(totalsFor('2027-05-01', location: $this->station)['rows'])->toBe([])
        ->and(totalsFor('2027-05-01')['total_pence'])->toBe(266667);

    // Their last part month still needs an amount.
    $this->put(route('pay.part-month', [$this->station, $morgan]), ['month' => '2027-04-01', 'amount' => '1200'])->assertSessionHasNoErrors();
    expect(totalsFor('2027-04-01', location: $this->station)['total_pence'])->toBe(120000);
});

test('pay can’t be changed for someone who never worked at the location', function () {
    $morgan = makeStaff('Morgan Miles', manager());

    $this->put(route('pay.overtime', [$this->station, $morgan]), ['week' => '2027-05-03', 'minutes' => 0])->assertNotFound();
    $this->put(route('pay.part-month', [$this->station, $morgan]), ['month' => '2027-05-01', 'amount' => '1'])->assertNotFound();
});

test('an export is for one location, in its currency', function () {
    $this->station->update(['currency' => Currency::EUR]);
    $sam = makeStaff(payType: [hourly(1200), hourly(1500, location: $this->station)]);
    workDay($sam, '2027-05-04');
    workDay($sam, '2027-05-05', $this->station->id);

    $response = $this->get(route('pay.export', [$this->station, 'date' => '2027-05-01']))->assertDownload('station-road-hours-and-pay-2027-05.xlsx');
    $sheets = readSpreadsheet($response->streamedContent());
    expect($sheets['Totals'][0])->toContain('Total (EUR)')
        ->and($sheets['Records'])->toHaveCount(2)
        ->and($sheets['Records'][1]['C'])->toBe('2027-05-05');
});
