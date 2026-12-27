<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A second, empty database as it was just before pay was separated. */
beforeEach(function () {
    config(['database.connections.before' => [...config('database.connections.sqlite'), 'database' => ':memory:']]);
    $this->usualConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('before');
    $files = array_filter(glob(database_path('migrations/*.php')), fn (string $file) => basename($file) < '2026_12_27_000021');
    $this->artisan('migrate', ['--path' => array_values($files), '--realpath' => true])->assertSuccessful();
});

afterEach(fn () => DB::setDefaultConnection($this->usualConnection));

function separatePay(): void
{
    (require database_path('migrations/2026_12_27_000021_separate_pay.php'))->up();
}

function addRow(string $table, array $values): int
{
    return DB::table($table)->insertGetId($values);
}

function addOldPayType(string $name, string $kind, array $amounts): int
{
    $id = addRow('pay_types', ['name' => $name, 'kind' => $kind]);
    addRow('pay_rates', ['pay_type_id' => $id, 'starts_on' => '2026-01-01', ...$amounts]);
    addRow('paid_break_rules', ['pay_type_id' => $id, 'starts_on' => '2026-01-01', 'paid_break_minutes' => 20]);

    return $id;
}

/** @param list<int> $locationIds */
function addOldStaff(string $name, array $locationIds): int
{
    $id = addRow('staff', ['name' => $name, 'email' => "{$name}@example.com", 'start_date' => '2026-01-01']);

    foreach ($locationIds as $locationId) {
        DB::table('location_staff')->insert(['staff_id' => $id, 'location_id' => $locationId]);
    }

    return $id;
}

/** @return list<array{string|null, string}> each pay type and the day it starts */
function payLines(int $staffId, int $locationId): array
{
    return DB::table('staff_pay_types')
        ->leftJoin('pay_types', fn ($join) => $join->on('pay_types.id', 'pay_type_id')->on('pay_types.location_id', 'staff_pay_types.location_id'))
        ->where('staff_id', $staffId)
        ->where('staff_pay_types.location_id', $locationId)
        ->orderBy('starts_on')
        ->get(['name', 'starts_on'])
        ->map(fn (stdClass $line) => [$line->name, substr($line->starts_on, 0, 10)])
        ->all();
}

test('everyone keeps their pay at each location, but a salary only where they work most', function () {
    DB::table('business_settings')->insert(['brand_name' => 'Cafe', 'brand_colour' => '#fde047', 'currency' => 'EUR']);
    [$high, $station] = array_map(fn (string $name) => addRow('locations', ['name' => $name, 'address' => 'Here', 'latitude' => 51, 'longitude' => 0]), ['High Street', 'Station Road']);
    $hourly = addOldPayType('Hourly', 'hourly', ['hourly_rate_pence' => 1250]);
    $manager = addOldPayType('Manager', 'salary_overtime', ['yearly_salary_pence' => 3200000, 'contracted_weekly_minutes' => 2400, 'overtime_rate_pence' => 1800]);
    addOldPayType('Unused', 'hourly', ['hourly_rate_pence' => 1100]);
    [$sam, $morgan, $casey] = [addOldStaff('sam', [$high, $station]), addOldStaff('morgan', [$high, $station]), addOldStaff('casey', [$high])];

    // Sam’s first line began after the start date, which it always covered anyway.
    foreach ([[$sam, $hourly, '2026-02-01'], [$morgan, $hourly, '2026-01-01'], [$morgan, $manager, '2026-06-01'], [$casey, $hourly, '2026-01-01']] as [$staffId, $payTypeId, $day]) {
        addRow('staff_pay_types', ['staff_id' => $staffId, 'pay_type_id' => $payTypeId, 'starts_on' => $day]);
    }

    foreach ([[$morgan, $high, '2026-07-01'], [$morgan, $station, '2026-07-02'], [$morgan, $station, '2026-07-03'], [$casey, $station, '2026-07-02']] as [$staffId, $locationId, $day]) {
        addRow('attendance_records', ['staff_id' => $staffId, 'location_id' => $locationId, 'day' => $day, 'clocked_in_at' => "{$day} 09:00:00", 'clocked_out_at' => "{$day} 17:00:00"]);
    }

    addRow('overtime_approvals', ['staff_id' => $morgan, 'week_starts_on' => '2026-06-29', 'minutes' => 90]);
    addRow('part_month_salaries', ['staff_id' => $morgan, 'month_starts_on' => '2026-06-01', 'amount_pence' => 150000]);
    addRow('finalised_payrolls', ['starts_on' => '2026-07-01', 'ends_on' => '2026-07-31', 'finalised_at' => '2026-08-01 09:00:00']);

    separatePay();

    expect(payLines($sam, $high))->toBe([['Hourly', '2026-01-01']])
        ->and(payLines($sam, $station))->toBe([['Hourly', '2026-01-01']])
        ->and(payLines($morgan, $station))->toBe([['Hourly', '2026-01-01'], ['Manager', '2026-06-01']])
        // From then on there is no pay type here until the owner chooses one.
        ->and(payLines($morgan, $high))->toBe([['Hourly', '2026-01-01'], [null, '2026-06-01']])
        // Casey once worked at Station Road without being assigned there.
        ->and(payLines($casey, $station))->toBe([['Hourly', '2026-01-01']])
        ->and(DB::table('pay_types')->where('location_id', $high)->orderBy('name')->pluck('name')->all())->toBe(['Hourly', 'Unused'])
        ->and(DB::table('pay_types')->where('location_id', $station)->orderBy('name')->pluck('name')->all())->toBe(['Hourly', 'Manager', 'Unused'])
        ->and(DB::table('pay_types')->whereNull('location_id')->count())->toBe(0);

    $copies = DB::table('pay_types')->where('name', 'Hourly')->pluck('id');
    expect(DB::table('pay_rates')->whereIn('pay_type_id', $copies)->pluck('hourly_rate_pence')->all())->toBe([1250, 1250])
        ->and(DB::table('paid_break_rules')->whereIn('pay_type_id', $copies)->pluck('paid_break_minutes')->all())->toBe([20, 20])
        ->and(DB::table('locations')->pluck('currency')->all())->toBe(['EUR', 'EUR'])
        ->and(Schema::hasColumn('business_settings', 'currency'))->toBeFalse()
        ->and(DB::table('overtime_approvals')->sole())->toMatchObject(['location_id' => $station, 'staff_id' => $morgan, 'minutes' => 90])
        ->and(DB::table('part_month_salaries')->sole())->toMatchObject(['location_id' => $station, 'amount_pence' => 150000])
        ->and(DB::table('finalised_payrolls')->orderBy('location_id')->pluck('location_id')->all())->toBe([$high, $station])
        ->and(DB::select('pragma foreign_key_check'))->toBe([]);
});

test('someone with only a salary has no pay at their other location', function () {
    [$high, $station] = array_map(fn (string $name) => addRow('locations', ['name' => $name, 'address' => 'Here', 'latitude' => 51, 'longitude' => 0]), ['High Street', 'Station Road']);
    $office = addOldPayType('Office', 'fixed_salary', ['yearly_salary_pence' => 2900000]);
    $alex = addOldStaff('alex', [$high, $station]);
    addRow('staff_pay_types', ['staff_id' => $alex, 'pay_type_id' => $office, 'starts_on' => '2026-01-01']);

    separatePay();

    expect(payLines($alex, $high))->toBe([['Office', '2026-01-01']])->and(payLines($alex, $station))->toBe([]);
});

test('separating pay works on an empty copy', function () {
    addOldPayType('Hourly', 'hourly', ['hourly_rate_pence' => 1250]);

    separatePay();

    expect(Schema::hasColumn('locations', 'currency'))->toBeTrue()->and(DB::table('staff_pay_types')->count())->toBe(0);
});
