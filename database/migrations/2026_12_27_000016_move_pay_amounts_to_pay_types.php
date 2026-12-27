<?php

use App\Models\Staff;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const AMOUNTS = ['hourly_rate_pence', 'yearly_salary_pence', 'contracted_weekly_minutes', 'overtime_rate_pence'];

    /** @var array<int, string> the names of split pay types before their amounts were added */
    private array $originalNames = [];

    /**
     * Each person had their own amounts. Now the pay type has them, and people only have a pay type.
     * A pay type whose people had different amounts is split, so nobody's pay changes on any day.
     */
    public function up(): void
    {
        Schema::create('staff_pay_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->foreignId('pay_type_id')->constrained();
            $table->date('starts_on');
            $table->timestamps();
            $table->unique(['staff_id', 'starts_on']);
        });
        Schema::create('pay_type_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_type_id')->constrained();
            $table->date('starts_on');
            $table->unsignedInteger('hourly_rate_pence')->nullable();
            $table->unsignedInteger('yearly_salary_pence')->nullable();
            $table->unsignedSmallInteger('contracted_weekly_minutes')->nullable();
            $table->unsignedInteger('overtime_rate_pence')->nullable();
            $table->timestamps();
            $table->unique(['pay_type_id', 'starts_on']);
        });

        $lines = DB::table('pay_rates')->orderBy('starts_on')->get();
        $newPayTypes = [];

        foreach ($lines->groupBy('pay_type_id') as $payTypeId => $payTypeLines) {
            foreach ($this->groupBySamePay($payTypeLines) as $position => $people) {
                $history = $this->changesOnly($people->first());
                $newId = $this->payTypeFor($payTypeId, $position === 0, $people->count() < $payTypeLines->unique('staff_id')->count(), $history->last());

                foreach ($history as $number => $line) {
                    DB::table('pay_type_rates')->insert([
                        ...$this->amounts($line),
                        'pay_type_id' => $newId,
                        'starts_on' => $number === 0 ? $people->flatten()->min('starts_on') : $line->starts_on,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                foreach ($people->keys() as $staffId) {
                    $newPayTypes[$staffId][$payTypeId] = $newId;
                }
            }
        }

        foreach ($lines->groupBy('staff_id') as $staffId => $personLines) {
            $previous = null;

            foreach ($personLines as $line) {
                $payTypeId = $newPayTypes[$staffId][$line->pay_type_id];

                if ($payTypeId !== $previous) {
                    DB::table('staff_pay_types')->insert(['staff_id' => $staffId, 'pay_type_id' => $payTypeId, 'starts_on' => $line->starts_on, 'created_at' => now(), 'updated_at' => now()]);
                }

                $previous = $payTypeId;
                // The old lines are going, so their history belongs to the person.
                DB::table('change_logs')
                    ->where('subject_type', 'App\Models\PayRate')
                    ->where('subject_id', $line->id)
                    ->update(['subject_type' => Staff::class, 'subject_id' => $staffId]);
            }
        }

        Schema::drop('pay_rates');
        Schema::rename('pay_type_rates', 'pay_rates');
    }

    public function down(): void
    {
        throw new RuntimeException('This can’t be undone. Restore a backup from before it instead.');
    }

    /**
     * People share a pay type only if their amounts were the same and changed on the same days.
     * The largest group comes first and keeps the original pay type.
     *
     * @param  Collection<int, stdClass>  $payTypeLines
     * @return Collection<int, Collection<array-key, Collection<int, stdClass>>> groups of people, each with their own lines
     */
    private function groupBySamePay(Collection $payTypeLines): Collection
    {
        return $payTypeLines
            ->groupBy('staff_id')
            ->groupBy(fn (Collection $lines) => $this->changesOnly($lines)
                // The first line also covers earlier days, so when it started makes no difference.
                ->map(fn (stdClass $line, int $number) => [$number === 0 ? null : $line->starts_on, $this->amounts($line)])
                ->toJson(), preserveKeys: true)
            ->sortByDesc(fn (Collection $people) => $people->count())
            ->values();
    }

    /**
     * @param  Collection<int, stdClass>  $lines
     * @return Collection<int, stdClass> without lines that repeat the amounts before them
     */
    private function changesOnly(Collection $lines): Collection
    {
        $previous = null;

        return $lines->filter(function (stdClass $line) use (&$previous) {
            $isChange = $this->amounts($line) !== $previous;
            $previous = $this->amounts($line);

            return $isChange;
        })->values();
    }

    /**
     * The original pay type for the first group, or a copy of it with the same paid breaks.
     */
    private function payTypeFor(int $payTypeId, bool $isOriginal, bool $isSplit, stdClass $latest): int
    {
        if (! $isSplit) {
            return $payTypeId;
        }

        $payType = (array) DB::table('pay_types')->find($payTypeId);

        if ($isOriginal) {
            $this->originalNames[$payTypeId] = $payType['name'];
            DB::table('pay_types')->where('id', $payTypeId)->update(['name' => $this->nameWith($payType['name'], $latest)]);

            return $payTypeId;
        }

        unset($payType['id']);
        $newId = DB::table('pay_types')->insertGetId([...$payType, 'name' => $this->nameWith($this->originalNames[$payTypeId], $latest)]);

        foreach (DB::table('paid_break_rules')->where('pay_type_id', $payTypeId)->get() as $rule) {
            $rule = (array) $rule;
            unset($rule['id']);
            DB::table('paid_break_rules')->insert([...$rule, 'pay_type_id' => $newId]);
        }

        return $newId;
    }

    /**
     * Such as "Hourly (12.50)", with a number after it if that is taken.
     */
    private function nameWith(string $name, stdClass $line): string
    {
        $amounts = array_filter([
            $line->hourly_rate_pence ? number_format($line->hourly_rate_pence / 100, 2) : null,
            $line->yearly_salary_pence ? number_format($line->yearly_salary_pence / 100, 2) : null,
            $line->contracted_weekly_minutes ? round($line->contracted_weekly_minutes / 60, 2).'h' : null,
            $line->overtime_rate_pence ? 'overtime '.number_format($line->overtime_rate_pence / 100, 2) : null,
        ]);
        $base = mb_substr($name, 0, 50).' ('.implode(', ', $amounts).')';
        $newName = $base;

        for ($number = 2; DB::table('pay_types')->where('name', $newName)->exists(); $number++) {
            $newName = "{$base} {$number}";
        }

        return $newName;
    }

    /**
     * @return array<string, int|null>
     */
    private function amounts(stdClass $line): array
    {
        return array_intersect_key((array) $line, array_flip(self::AMOUNTS));
    }
};
