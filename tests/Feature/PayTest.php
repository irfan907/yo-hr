<?php

use App\Enums\PayKind;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\PayType;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Pay\PayService;
use App\Modules\Staff\StaffService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo('2027-06-01 12:00');
    makeLocation();
});

/** @param list<array{string, string}> $breaks */
function approvedRecord(Staff $staff, string $planned, string $plannedEnd, string $in, string $out, array $breaks = [], ?bool $countsEarly = null): AttendanceRecord
{
    return makeRecord(makeShift($staff, $planned, $plannedEnd), $in, $out, $breaks, ['approved_at' => now(), 'counts_early_start' => $countsEarly]);
}

function totalsFor(string $date, bool $isMonth = true): array
{
    $day = CarbonImmutable::parse($date);

    return $isMonth
        ? app(PayService::class)->totals($day->startOfMonth(), $day->endOfMonth()->startOfDay(), true)
        : app(PayService::class)->totals($day->startOfWeek(), $day->startOfWeek()->addDays(6), false);
}

function hourly(int $pence, int $paidBreakMinutes = 0): PayType
{
    return makePayType(paidBreakMinutes: $paidBreakMinutes, amounts: ['hourly_rate_pence' => $pence]);
}

function manager(): PayType
{
    return makePayType(PayKind::SalaryOvertime);
}

/** A Monday to Saturday week of 46 hours. */
function workWeek(Staff $staff, string $monday, int $saturdayHours = 6): void
{
    foreach (range(0, 5) as $offset) {
        $day = CarbonImmutable::parse($monday)->addDays($offset)->toDateString();
        $end = $offset === 5 ? sprintf('%02d:00', 9 + $saturdayHours) : '17:00';
        approvedRecord($staff, "{$day} 09:00", "{$day} {$end}", "{$day} 09:00", "{$day} {$end}");
    }
}

test('worked examples for hourly pay', function (int $rate, int $paidBreak, array $record, ?bool $countsEarly, int $counted, int $pay) {
    [$planned, $plannedEnd, $in, $out, $break] = $record;
    approvedRecord(makeStaff(payType: hourly($rate, $paidBreak)), $planned, $plannedEnd, $in, $out, [$break], $countsEarly);

    $row = totalsFor($planned)['rows'][0];
    expect($row['counted_minutes'])->toBe($counted)->and($row['total_pence'])->toBe($pay);
})->with([
    'early in, late out' => [1275, 0, ['2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 08:52', '2027-05-04 17:06', ['2027-05-04 12:00', '2027-05-04 12:30']], false, 456, 9690],
    'late in' => [1450, 0, ['2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:12', '2027-05-04 17:00', ['2027-05-04 12:00', '2027-05-04 12:30']], null, 438, 10585],
    'night shift' => [1450, 0, ['2027-05-07 22:00', '2027-05-08 06:00', '2027-05-07 21:55', '2027-05-08 06:00', ['2027-05-08 01:00', '2027-05-08 01:30']], false, 450, 10875],
    'clocks go forward' => [1000, 0, ['2027-03-27 22:00', '2027-03-28 06:00', '2027-03-27 22:00', '2027-03-28 06:00', ['2027-03-28 03:00', '2027-03-28 03:30']], null, 390, 6500],
    'early start counted' => [1400, 0, ['2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 08:45', '2027-05-04 17:00', ['2027-05-04 12:00', '2027-05-04 12:30']], true, 465, 10850],
    'paid break' => [1400, 30, ['2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:00', '2027-05-04 17:00', ['2027-05-04 12:00', '2027-05-04 12:45']], null, 465, 10850],
]);

test('worked example for manager salary and overtime', function () {
    $morgan = makeStaff('Morgan Miles', manager());
    workWeek($morgan, '2027-05-03');

    $totals = totalsFor('2027-05-09');
    expect($totals['rows'][0]['salary_pence'])->toBe(266667)
        ->and($totals['rows'][0]['overtime_pay_pence'])->toBe(0)
        ->and($totals['overtime'][0]['worked_minutes'])->toBe(0)
        ->and(collect($totals['overtime'])->firstWhere('starts_on', '2027-05-03')['worked_minutes'])->toBe(360)
        ->and($totals['warnings'][0]['message'])->toContain('overtime not approved');

    app(PayService::class)->approveOvertime($morgan, CarbonImmutable::parse('2027-05-03'), 360);
    $totals = totalsFor('2027-05-09');
    expect($totals['rows'][0]['overtime_pay_pence'])->toBe(10800)->and($totals['total_pence'])->toBe(277467)->and($totals['warnings'])->toBe([]);
});

test('the clocks going back give a 9 hour night shift', function () {
    $this->travelTo('2026-11-01 12:00');
    $record = approvedRecord(makeStaff(), '2026-10-24 22:00', '2026-10-25 06:00', '2026-10-24 22:00', '2026-10-25 06:00');

    expect(app(PayService::class)->countedMinutes($record))->toBe(540);
});

test('overtime can be approved in part once every record in the week is approved', function () {
    $this->actingAs(User::factory()->create());
    $morgan = makeStaff('Morgan Miles', manager());
    workWeek($morgan, '2027-05-03');
    $record = AttendanceRecord::query()->first();
    $record->update(['approved_at' => null]);
    $approve = fn (int $minutes) => $this->put(route('pay.overtime', $morgan), ['week' => '2027-05-03', 'minutes' => $minutes]);

    $approve(120)->assertSessionHasErrors(['minutes' => 'Approve every record in the week first.']);
    $record->update(['approved_at' => now()]);
    $approve(361)->assertSessionHasErrors('minutes');
    $approve(120)->assertSessionHasNoErrors();
    expect(totalsFor('2027-05-09')['rows'][0]['overtime_pay_pence'])->toBe(3600);

    $this->actingAs($morgan, 'staff')->getJson('/api/hours?week=2027-05-03')->assertJsonPath('overtime', ['minutes' => 360, 'approved_minutes' => 120, 'status' => 'Partly approved']);

    // Reopening a record means the overtime must be approved again.
    auth()->shouldUse('web');
    $this->put(route('records.reopen', $record), ['reason' => 'Wrong time']);
    expect(app(PayService::class)->weekOvertime($morgan, CarbonImmutable::parse('2027-05-03'))['approved_minutes'])->toBeNull()
        ->and(ChangeLog::query()->where('action', 'overtime approval cleared')->count())->toBe(1);
});

test('overtime cannot be approved before the week has finished', function () {
    $this->travelTo('2027-05-08 18:00');
    $morgan = makeStaff('Morgan Miles', manager());
    workWeek($morgan, '2027-05-03');

    expect(app(PayService::class)->weekOvertime($morgan, CarbonImmutable::parse('2027-05-03'))['can_approve'])->toBeFalse();
});

test('working fewer hours shows a shortfall and does not reduce salary', function () {
    approvedRecord(makeStaff('Morgan Miles', manager()), '2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:00', '2027-05-04 17:00');

    $totals = totalsFor('2027-05-04');
    expect(collect($totals['overtime'])->firstWhere('starts_on', '2027-05-03')['shortfall_minutes'])->toBe(1920)->and($totals['rows'][0]['salary_pence'])->toBe(266667);
});

test('a week’s overtime belongs to the month with its Sunday', function () {
    $morgan = makeStaff('Morgan Miles', manager());
    // Monday 26 April to Sunday 2 May.
    workWeek($morgan, '2027-04-26');
    app(PayService::class)->approveOvertime($morgan, CarbonImmutable::parse('2027-04-26'), 360);

    expect(totalsFor('2027-04-01')['rows'][0]['overtime_minutes'])->toBe(0)->and(totalsFor('2027-05-01')['rows'][0]['overtime_minutes'])->toBe(360);
});

test('a night shift counts on the day, week and month it started', function () {
    $sam = makeStaff();
    // Sunday 28 February into Monday 1 March.
    approvedRecord($sam, '2027-02-28 22:00', '2027-03-01 06:00', '2027-02-28 22:00', '2027-03-01 06:00');

    expect(totalsFor('2027-02-01')['rows'][0]['counted_minutes'])->toBe(480)
        ->and(totalsFor('2027-03-01')['rows'])->toBe([])
        ->and(totalsFor('2027-02-28', isMonth: false)['rows'][0]['counted_minutes'])->toBe(480)
        ->and(totalsFor('2027-03-01', isMonth: false)['rows'])->toBe([]);
});

test('a rate change gives one row per rate and leaves earlier shifts alone', function () {
    $payType = hourly(1275);
    $sam = makeStaff(payType: $payType);
    approvedRecord($sam, '2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:00', '2027-05-04 17:00');
    approvedRecord($sam, '2027-05-12 09:00', '2027-05-12 17:00', '2027-05-12 09:00', '2027-05-12 17:00');
    $noAmounts = ['yearly_salary_pence' => null, 'contracted_weekly_minutes' => null, 'overtime_rate_pence' => null];
    app(StaffService::class)->setAmounts($payType, ['hourly_rate_pence' => 1300, ...$noAmounts], CarbonImmutable::parse('2027-05-12'));

    expect(array_column(totalsFor('2027-05-01')['rows'], 'total_pence'))->toBe([10200, 10400]);
});

test('unapproved and incomplete records are left out and listed', function () {
    $sam = makeStaff();
    approvedRecord($sam, '2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:00', '2027-05-04 17:00');
    makeRecord(makeShift($sam, '2027-05-05 09:00', '2027-05-05 17:00'), '2027-05-05 09:00', '2027-05-05 17:00');
    makeRecord(makeShift($sam, '2027-05-06 09:00', '2027-05-06 17:00'), '2027-05-06 09:00', null, changes: ['is_open' => null]);

    $totals = totalsFor('2027-05-01');
    expect($totals['rows'][0]['counted_minutes'])->toBe(480)->and(array_column($totals['warnings'], 'message'))->toBe(['Wed 5 May: not approved', 'Thu 6 May: no clock-out']);
});

test('a part month needs the salary amount from the owner', function () {
    $this->actingAs(User::factory()->create());
    $morgan = makeStaff('Morgan Miles', manager(), startDate: '2027-05-10');

    $totals = totalsFor('2027-05-01');
    expect($totals['part_months'][0])->toMatchArray(['reason' => 'Started 10 May', 'amount_pence' => null])
        ->and($totals['rows'][0]['total_pence'])->toBe(0)->and($totals['warnings'][0]['message'])->toContain('Part month');

    $this->put(route('pay.part-month', $morgan), ['month' => '2027-05-01', 'amount' => '1850.50'])->assertSessionHasNoErrors();
    expect(totalsFor('2027-05-01')['rows'][0]['salary_pence'])->toBe(185050);
    $this->put(route('pay.part-month', $morgan), ['month' => '2027-06-01', 'amount' => '1'])->assertSessionHasErrors('amount');
});

test('a pay type change partway through a week asks the owner to enter the overtime', function () {
    $morgan = makeStaff('Morgan Miles', hourly(1500));
    // 1 April 2027 is a Thursday.
    app(StaffService::class)->changePayType($morgan, manager(), CarbonImmutable::parse('2027-04-01'));
    workWeek($morgan, '2027-03-29');

    $week = app(PayService::class)->weekOvertime($morgan, CarbonImmutable::parse('2027-03-29'));
    expect($week['needs_entry'])->toBeTrue()->and($week['worked_minutes'])->toBeNull();
    expect(array_column(totalsFor('2027-04-01')['warnings'], 'message'))->toContain('Week of Mon 29 Mar: the pay type changed, so enter any overtime');

    app(PayService::class)->approveOvertime($morgan, CarbonImmutable::parse('2027-03-29'), 60);
    expect(totalsFor('2027-04-01')['rows'][0]['overtime_pay_pence'])->toBe(1800);
});

test('a salary that starts or stops partway through a month needs the amount from the owner', function (bool $startsSalary) {
    $this->actingAs(User::factory()->create());
    $types = [hourly(1500), manager()];
    [$first, $second] = $startsSalary ? $types : array_reverse($types);
    $morgan = makeStaff('Morgan Miles', $first);
    app(StaffService::class)->changePayType($morgan, $second, CarbonImmutable::parse('2027-05-12'));

    // The months either side are worked out as usual.
    expect(totalsFor('2027-04-01')['part_months'])->toBe([])
        ->and(totalsFor('2027-06-01')['part_months'])->toBe([])
        ->and(array_sum(array_column(totalsFor('2027-04-01')['rows'], 'salary_pence')))->toBe($startsSalary ? 0 : 266667)
        ->and(array_sum(array_column(totalsFor('2027-06-01')['rows'], 'salary_pence')))->toBe($startsSalary ? 266667 : 0);

    $may = totalsFor('2027-05-01');
    expect($may['part_months'][0])->toMatchArray(['reason' => 'Pay type changed', 'amount_pence' => null])
        ->and(array_column($may['warnings'], 'message'))->toContain('Part month: enter the salary amount');

    $this->put(route('pay.part-month', $morgan), ['month' => '2027-05-01', 'amount' => '1500'])->assertSessionHasNoErrors();
    expect(totalsFor('2027-05-01')['total_pence'])->toBe(150000);

    // Another change in May makes that amount out of date.
    app(StaffService::class)->changePayType($morgan->fresh(), hourly(1600), CarbonImmutable::parse('2027-05-20'));
    expect(totalsFor('2027-05-01')['part_months'][0]['amount_pence'])->toBeNull()
        ->and(ChangeLog::query()->where('action', 'part month salary cleared')->count())->toBe(1);
})->with(['starts' => true, 'stops' => false]);

test('a change of pay type with the same salary needs no amount', function () {
    $morgan = makeStaff('Morgan Miles', manager());
    app(StaffService::class)->changePayType($morgan, makePayType(PayKind::FixedSalary), CarbonImmutable::parse('2027-05-12'));

    expect(totalsFor('2027-05-01')['part_months'])->toBe([])->and(array_sum(array_column(totalsFor('2027-05-01')['rows'], 'salary_pence')))->toBe(266667);
});

test('changing pay type and back within a week still asks for the overtime', function () {
    $manager = manager();
    $morgan = makeStaff('Morgan Miles', $manager);
    app(StaffService::class)->changePayType($morgan, hourly(1500), CarbonImmutable::parse('2027-05-04'));
    app(StaffService::class)->changePayType($morgan->fresh(), $manager, CarbonImmutable::parse('2027-05-06'));

    expect(app(PayService::class)->weekOvertime($morgan->fresh(), CarbonImmutable::parse('2027-05-03'))['needs_entry'])->toBeTrue();
});

test('a weekly total leaves out monthly salary', function () {
    $morgan = makeStaff('Morgan Miles', manager());
    workWeek($morgan, '2027-05-03');
    app(PayService::class)->approveOvertime($morgan, CarbonImmutable::parse('2027-05-03'), 360);

    expect(totalsFor('2027-05-03', isMonth: false)['rows'][0])->toMatchArray(['salary_pence' => null, 'counted_minutes' => 2760, 'total_pence' => 10800]);
});

test('only the owner can open pay', function () {
    $this->get(route('pay.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('pay.index', ['period' => 'week', 'date' => '2027-05-04']))->assertOk();
});

/** @return array<string, list<list<string>>> cell text by sheet name */
function readSpreadsheet(string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'test');
    file_put_contents($path, $contents);
    $zip = new ZipArchive;
    $zip->open($path);
    $sheets = [];

    foreach (simplexml_load_string($zip->getFromName('xl/workbook.xml'))->sheets->sheet as $sheet) {
        $xml = simplexml_load_string($zip->getFromName("xl/worksheets/sheet{$sheet['sheetId']}.xml"));

        foreach ($xml->sheetData->row as $row) {
            $cells = [];

            foreach ($row->c as $cell) {
                $cells[preg_replace('/\d/', '', (string) $cell['r'])] = isset($cell->is) ? (string) $cell->is->t : (string) $cell->v;
            }

            $sheets[(string) $sheet['name']][] = $cells;
        }
    }

    unlink($path);

    return $sheets;
}

test('the export matches the totals and lists what was left out', function () {
    $this->actingAs(User::factory()->create());
    $sam = makeStaff('Sam <Shaw> & "Co"');
    $corrected = approvedRecord($sam, '2027-05-04 09:00', '2027-05-04 17:00', '2027-05-04 09:24', '2027-05-04 17:00');
    $this->put(route('records.reopen', $corrected), ['reason' => 'Wrong start']);
    $this->put(route('records.update', $corrected), ['clocked_in' => '2027-05-04T09:12', 'clocked_out' => '2027-05-04T17:00', 'breaks' => [], 'reason' => '=1+1 checked']);
    $this->put(route('records.approve', $corrected))->assertSessionHasNoErrors();
    makeRecord(makeShift($sam, '2027-05-05 09:00', '2027-05-05 17:00'), '2027-05-05 09:00', '2027-05-05 17:00');
    $morgan = makeStaff('Morgan Miles', manager());

    $response = $this->get(route('pay.export', ['period' => 'month', 'date' => '2027-05-01']))->assertOk()->assertDownload('hours-and-pay-2027-05.xlsx');
    $sheets = readSpreadsheet($response->streamedContent());

    expect(array_keys($sheets))->toBe(['Totals', 'Records', 'Left out'])
        ->and($sheets['Totals'][1])->toMatchArray(['A' => $morgan->name, 'I' => '2666.67', 'J' => '2666.67'])
        ->and($sheets['Totals'][2])->toMatchArray(['A' => 'Sam <Shaw> & "Co"', 'C' => '7.8', 'E' => '12.75', 'J' => '99.45'])
        ->and((float) $sheets['Totals'][3]['J'])->toBe(totalsFor('2027-05-01')['total_pence'] / 100)
        ->and($sheets['Records'])->toHaveCount(3)
        ->and($sheets['Records'][1]['L'])->toBe('Clock-in: Tue 4 May, 9:24am → Tue 4 May, 9:12am (=1+1 checked)')
        ->and($sheets['Left out'][1]['B'])->toBe('Wed 5 May: not approved');
});

test('a weekly export has no monthly salary', function () {
    $this->actingAs(User::factory()->create());
    makeStaff('Morgan Miles', manager());

    $sheets = readSpreadsheet($this->get(route('pay.export', ['period' => 'week', 'date' => '2027-05-04']))->streamedContent());
    expect($sheets['Totals'][0])->not->toContain('Monthly salary (GBP)')->and($sheets)->not->toHaveKey('Left out');
});
