<?php

namespace App\Modules\Pay;

use App\Enums\PayKind;
use App\Models\AttendanceBreak;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\FinalisedPayroll;
use App\Models\Location;
use App\Models\OvertimeApproval;
use App\Models\PartMonthSalary;
use App\Models\PayRate;
use App\Models\Staff;
use App\Models\StaffPayType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Counted hours, weekly overtime and gross pay, separately for each location. Pages never recalculate any of these.
 */
class PayService
{
    private const RECORD_DETAILS = ['staff.payHistory.payType.paidBreakRules', 'staff.payHistory.payType.payRates', 'shift', 'breaks', 'location'];

    /**
     * The minutes that count towards pay, or null while a time is missing.
     * An early start doesn't count until the owner says so.
     */
    public function countedMinutes(AttendanceRecord $record): ?int
    {
        if ($record->clocked_out_at === null || $record->rejected_at !== null) {
            return null;
        }

        $start = $record->clocked_in_at->startOfMinute();
        $end = $record->clocked_out_at->startOfMinute();

        if ($record->earlyMinutes() > 0 && ! $record->counts_early_start && $record->shift) {
            $start = $record->shift->starts_at;
        }

        if ($end->lte($start)) {
            return 0;
        }

        // Only breaks inside the counted time are taken off.
        $breakMinutes = $record->breaks->sum(function (AttendanceBreak $break) use ($start, $end) {
            $breakStart = $break->started_at->startOfMinute()->max($start);
            $breakEnd = ($break->ended_at ?? $break->started_at)->startOfMinute()->min($end);

            return max(0, (int) $breakStart->diffInMinutes($breakEnd));
        });
        $paidBreakMinutes = $record->staff->payTypeOn($record->day, $record->location_id)?->paidBreakMinutesOn($record->day) ?? 0;

        return (int) $start->diffInMinutes($end) - max(0, $breakMinutes - $paidBreakMinutes);
    }

    /**
     * One person's overtime at a location for a week, or null if they weren't on salary + overtime there.
     *
     * @return array{starts_on: string, counted_minutes: int, contracted_minutes: int|null, worked_minutes: int|null, shortfall_minutes: int, max_minutes: int, approved_minutes: int|null, needs_entry: bool, can_approve: bool, rate: PayRate}|null
     */
    public function weekOvertime(Location $location, Staff $staff, CarbonImmutable $monday): ?array
    {
        return $this->describeOvertime($location, $staff, $monday, $this->records($location, $monday, $monday->addDays(6), $staff));
    }

    /**
     * Approve all, part or none of a week's overtime.
     */
    public function approveOvertime(Location $location, Staff $staff, CarbonImmutable $monday, int $minutes): void
    {
        $week = $this->weekOvertime($location, $staff, $monday);
        // Overtime belongs to the week or month with its Sunday.
        $finalised = $this->finalisedProblem($location, $monday->addDays(6));
        $problem = match (true) {
            $finalised !== null => $finalised,
            $week === null => 'This person has no overtime.',
            ! $week['can_approve'] => 'Approve every record in the week first.',
            $minutes > $week['max_minutes'] => 'That is more than the overtime worked.',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['minutes' => $problem]);
        }

        $approval = $this->findOvertimeApproval($location->id, $staff, $monday) ?? new OvertimeApproval(['location_id' => $location->id, 'staff_id' => $staff->id, 'week_starts_on' => $monday]);
        $old = $approval->exists ? ['minutes' => $approval->minutes] : null;
        $approval->fill(['minutes' => $minutes])->save();
        ChangeLog::record($staff, 'overtime approved', $old, ['minutes' => $minutes, 'week_starts_on' => $monday->toDateString()]);
    }

    /**
     * The week's records changed, so the owner has to approve its overtime again.
     */
    public function clearOvertimeApproval(AttendanceRecord $record): void
    {
        $monday = $record->day->startOfWeek(CarbonImmutable::MONDAY);
        $approval = $this->findOvertimeApproval($record->location_id, $record->staff, $monday);

        if ($approval) {
            ChangeLog::record($record->staff, 'overtime approval cleared', ['minutes' => $approval->minutes, 'week_starts_on' => $monday->toDateString()], null, 'A record in this week changed');
            $approval->delete();
        }
    }

    public function setPartMonthSalary(Location $location, Staff $staff, CarbonImmutable $month, int $pence): void
    {
        $firstDay = $month->startOfMonth();

        // Only the month's own payroll has salaries. A finalised week in it doesn't.
        if ($payroll = $this->findFinalised($location, $firstDay, $firstDay->endOfMonth()->startOfDay())) {
            throw ValidationException::withMessages(['amount' => $this->describeLock($payroll)]);
        }

        if (! $this->salaryRateIn($location, $staff, $firstDay) || ! $this->isPartMonth($location, $staff, $firstDay)) {
            throw ValidationException::withMessages(['amount' => 'This person’s full monthly salary is worked out for them.']);
        }

        $salary = $this->findPartMonthSalary($location, $staff, $firstDay) ?? new PartMonthSalary(['location_id' => $location->id, 'staff_id' => $staff->id, 'month_starts_on' => $firstDay]);
        $old = $salary->exists ? ['amount_pence' => $salary->amount_pence] : null;
        $salary->fill(['amount_pence' => $pence])->save();
        ChangeLog::record($staff, 'part month salary entered', $old, ['amount_pence' => $pence, 'month_starts_on' => $firstDay->toDateString()]);
    }

    /**
     * A location's gross pay from approved records, for a week or a calendar month.
     *
     * @return array{
     *     rows: list<array{staff_id: int, staff: string, pay_type: string, kind: string, counted_minutes: int, overtime_minutes: int, hourly_rate_pence: int|null, yearly_salary_pence: int|null, overtime_rate_pence: int|null, salary_pence: int|null, overtime_pay_pence: int, total_pence: int}>,
     *     overtime: list<array<string, mixed>>,
     *     part_months: list<array{staff_id: int, staff: string, amount_pence: int|null, reason: string}>,
     *     warnings: list<array{staff: string, message: string, record_id: int|null}>,
     *     total_pence: int
     * }
     */
    public function totals(Location $location, CarbonImmutable $from, CarbonImmutable $to, bool $isMonth): array
    {
        // A month's first Sunday can end a week that started in the month before.
        $records = $this->records($location, $from->startOfWeek(CarbonImmutable::MONDAY), $to)->groupBy('staff_id');
        $rows = $overtime = $partMonths = $warnings = [];

        foreach (Staff::query()->knownAt($location)->with(['payHistory.payType.paidBreakRules', 'payHistory.payType.payRates'])->orderBy('name')->get() as $staff) {
            $all = $records->get($staff->id) ?? new Collection;
            $inPeriod = $all->filter(fn (AttendanceRecord $record) => $record->day->gte($from));
            $lines = [];

            foreach ($inPeriod as $record) {
                if ($record->approved_at === null) {
                    $warnings[] = ['staff' => $staff->name, 'message' => "{$record->day->format('D j M')}: ".($record->clocked_out_at ? 'not approved' : 'no clock-out'), 'record_id' => $record->id];

                    continue;
                }

                if ($rate = $staff->payRateOn($record->day, $location->id)) {
                    $this->line($lines, $rate)['counted_minutes'] += $this->countedMinutes($record) ?? 0;
                } else {
                    $warnings[] = ['staff' => $staff->name, 'message' => "{$record->day->format('D j M')}: no pay type at this location", 'record_id' => $record->id];
                }
            }

            foreach ($this->mondaysEndingIn($from, $to) as $monday) {
                $week = $this->describeOvertime($location, $staff, $monday, $all->filter(fn (AttendanceRecord $record) => $record->day->betweenIncluded($monday, $monday->addDays(6))));

                if (! $week || ($week['counted_minutes'] === 0 && ! $this->wasEmployed($location, $staff, $monday, $monday->addDays(6)))) {
                    continue;
                }

                $this->line($lines, $week['rate'])['overtime_minutes'] += $week['approved_minutes'] ?? 0;
                $overtime[] = ['staff_id' => $staff->id, 'staff' => $staff->name, ...array_diff_key($week, ['rate' => true])];

                if ($week['approved_minutes'] === null && ($week['needs_entry'] ? $week['counted_minutes'] > 0 : $week['worked_minutes'] > 0)) {
                    $warnings[] = ['staff' => $staff->name, 'record_id' => null, 'message' => "Week of {$monday->format('D j M')}: ".($week['needs_entry'] ? 'the pay type changed, so enter any overtime' : 'overtime not approved')];
                }
            }

            $rate = $isMonth && $this->wasEmployed($location, $staff, $from, $to) ? $this->salaryRateIn($location, $staff, $from) : null;

            if ($rate) {
                $salary = (int) round((int) $rate->yearly_salary_pence / 12);

                if ($this->isPartMonth($location, $staff, $from)) {
                    $salary = $this->findPartMonthSalary($location, $staff, $from)?->amount_pence;
                    $partMonths[] = ['staff_id' => $staff->id, 'staff' => $staff->name, 'amount_pence' => $salary, 'reason' => $this->partMonthReason($location, $staff, $from)];
                }

                if ($salary === null) {
                    $warnings[] = ['staff' => $staff->name, 'message' => 'Part month: enter the salary amount', 'record_id' => null];
                }

                $this->line($lines, $rate)['salary_pence'] = $salary;
            }

            foreach ($lines as $line) {
                $rows[] = ['staff_id' => $staff->id, 'staff' => $staff->name, ...$this->payLine($line)];
            }
        }

        return [
            'rows' => $rows,
            'overtime' => $overtime,
            'part_months' => $partMonths,
            'warnings' => $warnings,
            'total_pence' => array_sum(array_column($rows, 'total_pence')),
        ];
    }

    public function findFinalised(Location $location, CarbonImmutable $from, CarbonImmutable $to): ?FinalisedPayroll
    {
        return FinalisedPayroll::query()->where('location_id', $location->id)->whereDate('starts_on', $from)->whereDate('ends_on', $to)->first();
    }

    /**
     * Why nothing in these days can change, or null if it can.
     */
    public function finalisedProblem(Location $location, CarbonImmutable $from, ?CarbonImmutable $to = null): ?string
    {
        $payroll = FinalisedPayroll::query()
            ->where('location_id', $location->id)
            ->whereDate('starts_on', '<=', $to ?? $from)
            ->whereDate('ends_on', '>=', $from)
            ->orderBy('starts_on')
            ->first();

        return $payroll ? $this->describeLock($payroll) : null;
    }

    private function describeLock(FinalisedPayroll $payroll): string
    {
        return "Payroll for {$payroll->starts_on->format('j M')} to {$payroll->ends_on->format('j M Y')} is finalised. Undo that in Hours and pay first.";
    }

    /**
     * Why pay can't change from this day, or null if it can. It would change what was already paid.
     */
    public function payChangeProblem(int $locationId, CarbonImmutable $startsOn): ?string
    {
        $last = FinalisedPayroll::query()->where('location_id', $locationId)->whereDate('ends_on', '>=', $startsOn)->latest('ends_on')->first();

        return $last ? "Payroll is finalised up to {$last->ends_on->format('j M Y')}. Choose a later day, or undo that in Hours and pay first." : null;
    }

    /**
     * Finish paying a period, once it is over and nothing is left out of its totals.
     *
     * @param  callable(): int  $deletePhotos  gives how many were deleted
     */
    public function finalise(Location $location, CarbonImmutable $from, CarbonImmutable $to, bool $isMonth, callable $deletePhotos): int
    {
        // Checked and saved in one go, so two people can't both finalise it and nothing changes in between.
        $payroll = DB::transaction(function () use ($location, $from, $to, $isMonth) {
            $totals = $this->totals($location, $from, $to, $isMonth);
            $problem = match (true) {
                $to->gte(today()) => 'This period hasn’t finished yet.',
                $this->findFinalised($location, $from, $to) !== null => 'This payroll is already finalised.',
                $totals['warnings'] !== [] => 'Something is still left out of these totals. Sort that out first.',
                default => null,
            };

            if ($problem) {
                throw ValidationException::withMessages(['finalise' => $problem]);
            }

            return FinalisedPayroll::query()->create([
                'location_id' => $location->id,
                'starts_on' => $from,
                'ends_on' => $to,
                'finalised_at' => now(),
                // The location's currency can change later.
                'totals' => [...$totals, 'currency' => $location->currency->value],
            ]);
        });
        // Files can't be put back, so only once it is really saved.
        $photosDeleted = $deletePhotos();
        ChangeLog::record($payroll, 'payroll finalised', null, [...$this->describePeriod($payroll), 'photos_deleted' => $photosDeleted], locationId: $location->id);

        return $photosDeleted;
    }

    /**
     * Let the period change again. Its totals are worked out afresh, and its photos stay deleted.
     */
    public function undoFinalise(FinalisedPayroll $payroll, string $reason): void
    {
        ChangeLog::record($payroll, 'payroll finalising undone', $this->describePeriod($payroll), null, $reason, $payroll->location_id);
        $payroll->delete();
    }

    /**
     * @return array{period: string}
     */
    private function describePeriod(FinalisedPayroll $payroll): array
    {
        return ['period' => "{$payroll->starts_on->format('j M Y')} to {$payroll->ends_on->format('j M Y')}"];
    }

    /**
     * Every record at a location that could count in these days, oldest first.
     *
     * @return Collection<int, AttendanceRecord>
     */
    public function records(Location $location, CarbonImmutable $from, CarbonImmutable $to, ?Staff $staff = null): Collection
    {
        return $location->records()
            ->whereDate('day', '>=', $from)
            ->whereDate('day', '<=', $to)
            ->when($staff, fn (Builder $query) => $query->where('staff_id', $staff?->id))
            ->whereNull('rejected_at')
            ->with(self::RECORD_DETAILS)
            ->orderBy('clocked_in_at')
            ->get();
    }

    /**
     * @param  Collection<int, AttendanceRecord>  $records  that week's records
     * @return array{starts_on: string, counted_minutes: int, contracted_minutes: int|null, worked_minutes: int|null, shortfall_minutes: int, max_minutes: int, approved_minutes: int|null, needs_entry: bool, can_approve: bool, rate: PayRate}|null
     */
    private function describeOvertime(Location $location, Staff $staff, CarbonImmutable $monday, Collection $records): ?array
    {
        $sunday = $monday->addDays(6);
        $rates = $this->ratesIn($location, $staff, $monday, $sunday);
        $rate = $rates->last(fn (PayRate $rate) => $rate->payType->kind === PayKind::SalaryOvertime);

        if (! $rate) {
            return null;
        }

        $countedMinutes = (int) $records->sum(fn (AttendanceRecord $record) => $this->countedMinutes($record));
        // Contracted hours can't be split between two pay types, so the owner decides.
        $needsEntry = $rates->unique('pay_type_id')->count() > 1;
        $contracted = $needsEntry ? null : (int) $rate->contracted_weekly_minutes;
        $worked = $contracted === null ? null : max(0, $countedMinutes - $contracted);
        $approved = $this->findOvertimeApproval($location->id, $staff, $monday)?->minutes;

        return [
            'starts_on' => $monday->toDateString(),
            'counted_minutes' => $countedMinutes,
            'contracted_minutes' => $contracted,
            'worked_minutes' => $worked,
            'shortfall_minutes' => $contracted === null ? 0 : max(0, $contracted - $countedMinutes),
            'max_minutes' => $worked ?? $countedMinutes,
            // If a later pay or break change reduced the overtime, never pay more than was worked.
            'approved_minutes' => $approved === null ? null : min($approved, $worked ?? $countedMinutes),
            'needs_entry' => $needsEntry,
            'can_approve' => $sunday->isPast() && ! $sunday->isToday() && $records->isNotEmpty() && $records->every(fn (AttendanceRecord $record) => $record->approved_at !== null),
            'rate' => $rate,
        ];
    }

    /**
     * One line of pay for each rate, so a change during the period shows separately.
     *
     * @param  array<string, array{rate: PayRate, counted_minutes: int, overtime_minutes: int, salary_pence: int|null}>  $lines
     * @return array{rate: PayRate, counted_minutes: int, overtime_minutes: int, salary_pence: int|null}
     */
    private function &line(array &$lines, PayRate $rate): array
    {
        $key = "{$rate->pay_type_id}-{$rate->hourly_rate_pence}-{$rate->overtime_rate_pence}";
        $lines[$key] ??= ['rate' => $rate, 'counted_minutes' => 0, 'overtime_minutes' => 0, 'salary_pence' => null];
        // The latest salary is the one to show.
        $lines[$key]['rate'] = $rate->starts_on->gt($lines[$key]['rate']->starts_on) ? $rate : $lines[$key]['rate'];

        return $lines[$key];
    }

    /**
     * Rounds to the penny once for each amount.
     *
     * @param  array{rate: PayRate, counted_minutes: int, overtime_minutes: int, salary_pence: int|null}  $line
     * @return array{pay_type: string, kind: string, counted_minutes: int, overtime_minutes: int, hourly_rate_pence: int|null, yearly_salary_pence: int|null, overtime_rate_pence: int|null, salary_pence: int|null, overtime_pay_pence: int, total_pence: int}
     */
    private function payLine(array $line): array
    {
        $rate = $line['rate'];
        $hourlyPay = (int) round($line['counted_minutes'] * ($rate->hourly_rate_pence ?? 0) / 60);
        $overtimePay = (int) round($line['overtime_minutes'] * ($rate->overtime_rate_pence ?? 0) / 60);

        return [
            'pay_type' => $rate->payType->name,
            'kind' => $rate->payType->kind->value,
            'counted_minutes' => $line['counted_minutes'],
            'overtime_minutes' => $line['overtime_minutes'],
            'hourly_rate_pence' => $rate->hourly_rate_pence,
            'yearly_salary_pence' => $rate->yearly_salary_pence,
            'overtime_rate_pence' => $rate->overtime_rate_pence,
            'salary_pence' => $line['salary_pence'],
            'overtime_pay_pence' => $overtimePay,
            'total_pence' => $hourlyPay + $overtimePay + ($line['salary_pence'] ?? 0),
        ];
    }

    /**
     * @return list<CarbonImmutable> the Mondays of weeks whose Sunday is in these days
     */
    private function mondaysEndingIn(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $mondays = [];

        for ($monday = $from->startOfWeek(CarbonImmutable::MONDAY); $monday->addDays(6)->startOfDay()->lte($to); $monday = $monday->addWeek()) {
            $mondays[] = $monday;
        }

        return $mondays;
    }

    /**
     * Whether someone was working at this location. Leaving only this one ends their pay type here instead.
     */
    private function wasEmployed(Location $location, Staff $staff, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return $this->startedOn($location, $staff)->lte($to) && ($staff->left_on === null || $staff->left_on->gte($from->startOfDay()));
    }

    /**
     * Someone can join another location long after their own start date.
     */
    private function startedOn(Location $location, Staff $staff): CarbonImmutable
    {
        $firstLine = $staff->payHistory->firstWhere('location_id', $location->id);

        return $firstLine ? $staff->start_date->max($firstLine->starts_on) : $staff->start_date;
    }

    /**
     * What someone was on during these days: on the first day, after each change of pay type, and on the last day.
     * Null while they had no pay type at this location.
     *
     * @return SupportCollection<int, PayRate|null>
     */
    private function payIn(Location $location, Staff $staff, CarbonImmutable $from, CarbonImmutable $to): SupportCollection
    {
        $changes = $staff->payHistory
            ->where('location_id', $location->id)
            ->pluck('starts_on')
            ->filter(fn (CarbonImmutable $day) => $day->betweenIncluded($from, $to));

        return collect([$from, ...$changes, $to])->map(fn (CarbonImmutable $day) => $staff->payRateOn($day, $location->id));
    }

    /**
     * @return SupportCollection<int, PayRate>
     */
    private function ratesIn(Location $location, Staff $staff, CarbonImmutable $from, CarbonImmutable $to): SupportCollection
    {
        return $this->payIn($location, $staff, $from, $to)->filter()->values();
    }

    /**
     * The last salary someone was on in a month, or null if they had none all month.
     */
    private function salaryRateIn(Location $location, Staff $staff, CarbonImmutable $month): ?PayRate
    {
        return $this->ratesIn($location, $staff, $month->startOfMonth(), $month->endOfMonth())->last(fn (PayRate $rate) => $rate->yearly_salary_pence !== null);
    }

    /**
     * Whether the salary changed, started or stopped partway through a month because of a new pay type.
     */
    private function changesSalaryIn(Location $location, Staff $staff, CarbonImmutable $month): bool
    {
        return $this->payIn($location, $staff, $month->startOfMonth(), $month->endOfMonth())
            ->map(fn (?PayRate $rate) => $rate?->yearly_salary_pence)
            ->unique()
            ->count() > 1;
    }

    private function partMonthReason(Location $location, Staff $staff, CarbonImmutable $month): string
    {
        $startedOn = $this->startedOn($location, $staff);
        $stopped = $staff->payHistory->last(fn (StaffPayType $line) => $line->location_id === $location->id && $line->pay_type_id === null && $line->starts_on->isSameMonth($month));

        return implode(', ', array_filter([
            $startedOn->gt($month) ? "Started {$startedOn->format('j M')}" : null,
            match (true) {
                $stopped !== null => "Stopped working here {$stopped->starts_on->subDay()->format('j M')}",
                $this->changesSalaryIn($location, $staff, $month) => 'Pay type changed',
                default => null,
            },
            $staff->left_on?->lt($month->endOfMonth()->startOfDay()) ? "Left {$staff->left_on->format('j M')}" : null,
        ]));
    }

    private function isPartMonth(Location $location, Staff $staff, CarbonImmutable $month): bool
    {
        return $this->startedOn($location, $staff)->gt($month->startOfMonth())
            || $this->changesSalaryIn($location, $staff, $month)
            || ($staff->left_on !== null && $staff->left_on->lt($month->endOfMonth()->startOfDay()));
    }

    private function findOvertimeApproval(int $locationId, Staff $staff, CarbonImmutable $monday): ?OvertimeApproval
    {
        return OvertimeApproval::query()->where('location_id', $locationId)->where('staff_id', $staff->id)->whereDate('week_starts_on', $monday)->first();
    }

    private function findPartMonthSalary(Location $location, Staff $staff, CarbonImmutable $month): ?PartMonthSalary
    {
        return PartMonthSalary::query()->where('location_id', $location->id)->where('staff_id', $staff->id)->whereDate('month_starts_on', $month->startOfMonth())->first();
    }
}
