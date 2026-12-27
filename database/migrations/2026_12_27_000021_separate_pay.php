<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each location gets its own currency, pay types and payroll, and people get pay history at each one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', fn (Blueprint $table) => $table->string('currency', 3)->default('GBP'));

        if ($currency = DB::table('business_settings')->value('currency')) {
            DB::table('locations')->update(['currency' => $currency]);
        }

        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('currency'));

        // Work out who is paid where before anything moves.
        $homes = $this->homes();
        $lines = $this->linesAtEachLocation($homes);
        $overtime = DB::table('overtime_approvals')->get();
        $salaries = DB::table('part_month_salaries')->get();
        $finalised = DB::table('finalised_payrolls')->get();

        foreach (['staff_pay_types', 'overtime_approvals', 'part_month_salaries', 'finalised_payrolls'] as $table) {
            DB::table($table)->delete();
        }

        $this->addLocationColumns();
        $payTypes = $this->copyPayTypes($lines);

        foreach ($lines as $line) {
            DB::table('staff_pay_types')->insert([...$line, 'pay_type_id' => $line['pay_type_id'] ? $payTypes[$line['location_id']][$line['pay_type_id']] : null]);
        }

        foreach (['overtime_approvals' => $overtime, 'part_month_salaries' => $salaries] as $table => $rows) {
            foreach ($rows as $row) {
                DB::table($table)->insert([...(array) $row, 'location_id' => $homes[$row->staff_id]]);
            }
        }

        foreach ($finalised as $payroll) {
            foreach (DB::table('locations')->pluck('id') as $locationId) {
                DB::table('finalised_payrolls')->insert([...array_diff_key((array) $payroll, ['id' => true]), 'location_id' => $locationId]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This can’t be undone. Restore a backup from before it instead.');
    }

    /**
     * The one location that keeps someone's salary and overtime: where they have worked most.
     *
     * @return array<int, int> by staff id
     */
    private function homes(): array
    {
        $worked = DB::table('attendance_records')->groupBy('staff_id', 'location_id')->selectRaw('staff_id, location_id, count(*) as total')->get()
            ->mapWithKeys(fn (stdClass $row) => ["{$row->staff_id}-{$row->location_id}" => $row->total]);

        return DB::table('location_staff')->orderBy('location_id')->get()
            ->groupBy('staff_id')
            ->map(fn (Collection $places, int $staffId) => $places->sortByDesc(fn (stdClass $place) => $worked["{$staffId}-{$place->location_id}"] ?? 0)->first()->location_id)
            ->all();
    }

    /**
     * Everyone's pay history at each location they work or have worked. A salary is only at their home
     * location, or they would be paid it twice. Elsewhere they have no pay type until the owner chooses one.
     *
     * @param  array<int, int>  $homes
     * @return list<array<string, mixed>>
     */
    private function linesAtEachLocation(array $homes): array
    {
        $places = collect(['location_staff', 'shifts', 'attendance_records'])
            ->flatMap(fn (string $table) => DB::table($table)->select('staff_id', 'location_id')->distinct()->get())
            ->groupBy('staff_id')
            ->map(fn (Collection $rows) => $rows->pluck('location_id')->unique());
        $kinds = DB::table('pay_types')->pluck('kind', 'id');
        $startDates = DB::table('staff')->pluck('start_date', 'id');
        $lines = [];

        foreach (DB::table('staff_pay_types')->orderBy('starts_on')->get()->groupBy('staff_id') as $staffId => $history) {
            foreach ($places[$staffId] ?? [] as $locationId) {
                $previous = null;

                foreach ($history as $number => $line) {
                    $isHere = $kinds[$line->pay_type_id] === 'hourly' || $locationId === $homes[$staffId];
                    $payTypeId = $isHere ? $line->pay_type_id : null;

                    if ($payTypeId !== $previous) {
                        $lines[] = [
                            ...array_diff_key((array) $line, ['id' => true]),
                            'location_id' => $locationId,
                            'pay_type_id' => $payTypeId,
                            // The first line always covered earlier days too.
                            'starts_on' => $number === 0 ? min($line->starts_on, $startDates[$staffId]) : $line->starts_on,
                        ];
                    }

                    $previous = $payTypeId;
                }
            }
        }

        return $lines;
    }

    private function addLocationColumns(): void
    {
        Schema::table('pay_types', fn (Blueprint $table) => $table->foreignId('location_id')->nullable()->after('id')->constrained());

        $keys = [
            'staff_pay_types' => ['staff_id', 'starts_on'],
            'overtime_approvals' => ['staff_id', 'week_starts_on'],
            'part_month_salaries' => ['staff_id', 'month_starts_on'],
            'finalised_payrolls' => ['starts_on', 'ends_on'],
        ];

        foreach ($keys as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns) {
                $table->dropUnique($columns);
                $table->foreignId('location_id')->nullable()->after('id')->constrained();
            });
            Schema::table($name, function (Blueprint $table) use ($columns) {
                $table->foreignId('location_id')->nullable(false)->change();
                $table->unique(['location_id', ...$columns]);
            });
        }

        Schema::table('staff_pay_types', function (Blueprint $table) {
            // Empty from the day someone stops being paid at this location.
            $table->foreignId('pay_type_id')->nullable()->change();
        });

        Schema::table('finalised_payrolls', function (Blueprint $table) {
            // What was paid, so nothing changed later can alter it.
            $table->json('totals')->nullable();
        });
    }

    /**
     * The first location using a pay type keeps it, and the others get a copy. One nobody uses goes to every location.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<int, array<int, int>> the new id, by location and old id
     */
    private function copyPayTypes(array $lines): array
    {
        $users = collect($lines)->whereNotNull('pay_type_id')->groupBy('pay_type_id')->map(fn (Collection $lines) => $lines->pluck('location_id')->unique()->sort()->values());
        $everywhere = DB::table('locations')->orderBy('id')->pluck('id');
        $newIds = [];

        foreach (DB::table('pay_types')->get() as $payType) {
            foreach ($users[$payType->id] ?? $everywhere as $position => $locationId) {
                if ($position === 0) {
                    DB::table('pay_types')->where('id', $payType->id)->update(['location_id' => $locationId]);
                    $newIds[$locationId][$payType->id] = $payType->id;

                    continue;
                }

                $copyId = DB::table('pay_types')->insertGetId([...array_diff_key((array) $payType, ['id' => true]), 'location_id' => $locationId]);
                $newIds[$locationId][$payType->id] = $copyId;

                foreach (['pay_rates', 'paid_break_rules'] as $table) {
                    foreach (DB::table($table)->where('pay_type_id', $payType->id)->get() as $row) {
                        DB::table($table)->insert([...array_diff_key((array) $row, ['id' => true]), 'pay_type_id' => $copyId]);
                    }
                }
            }
        }

        return $newIds;
    }
};
