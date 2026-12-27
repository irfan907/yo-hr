<?php

namespace App\Modules\Staff;

use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\PaidBreakRule;
use App\Models\PartMonthSalary;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\Staff;
use App\Models\StaffPayType;
use App\Models\User;
use App\Modules\Pay\PayService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffService
{
    public function __construct(private PayService $payService) {}

    /**
     * Someone new works at the location of each pay type they are given, and at any where pay is chosen later.
     *
     * @param  array<string, mixed>  $details
     * @param  list<PayType>  $payTypes
     * @param  list<int>  $locationIds
     */
    public function add(array $details, array $payTypes, array $locationIds = []): Staff
    {
        return DB::transaction(function () use ($details, $payTypes, $locationIds) {
            $staff = Staff::query()->create($details);
            $staff->locations()->sync([...$locationIds, ...array_column($payTypes, 'location_id')]);

            foreach ($payTypes as $payType) {
                $this->changePayType($staff, $payType, $staff->start_date);
            }

            return $staff;
        });
    }

    /**
     * Save someone's details and locations. Pay at a location they no longer work at stops after today.
     *
     * @param  array<string, mixed>  $details
     * @param  list<int>  $locationIds
     */
    public function update(Staff $staff, array $details, array $locationIds): void
    {
        DB::transaction(function () use ($staff, $details, $locationIds) {
            $oldStart = $staff->start_date;
            // A new email must not hide that a manager's login is the same person.
            User::query()->where('is_owner', false)->whereNull('staff_id')->where('email', $staff->email)->update(['staff_id' => $staff->id]);
            $staff->fill($details);

            // The invite went to the old address, which may be someone else's.
            if ($staff->isDirty('email') && $staff->joined_at === null) {
                $staff->forceFill(['invite_token_hash' => null, 'invite_expires_at' => null]);
            }

            $staff->save();
            $changes = $staff->locations()->sync($locationIds);

            if (! $staff->start_date->isSameDay($oldStart)) {
                $this->moveFirstPay($staff, $oldStart);
            }

            foreach ($changes['detached'] as $locationId) {
                $this->stopPay($staff, (int) $locationId);
            }

            // Taken off by mistake today and put back, so the pay never stops.
            $staff->payHistory()->whereIn('location_id', $changes['attached'])->whereNull('pay_type_id')->whereDate('starts_on', '>', today())->delete();
        });

        $staff->unsetRelation('payHistory')->unsetRelation('locations');
    }

    /**
     * Pay that began on the start date still does after the start date is corrected.
     * Refused if that changes someone's first day at a location inside a finalised payroll.
     */
    private function moveFirstPay(Staff $staff, CarbonImmutable $oldStart): void
    {
        $earlier = $oldStart->min($staff->start_date);
        $later = $oldStart->max($staff->start_date);

        foreach ($staff->payHistory()->get()->groupBy('location_id') as $locationId => $lines) {
            $first = $lines->firstOrFail();
            $next = $lines->get(1);
            $isMoving = $first->starts_on->isSameDay($oldStart) && ($next === null || $next->starts_on->gt($staff->start_date));
            // Someone who joined this location later wasn't there before that day, whatever their start date.
            $changesFrom = $isMoving ? $earlier : $earlier->max($first->starts_on);

            if ($changesFrom->lte($later) && $problem = $this->payService->finalisedProblem(Location::query()->findOrFail($locationId), $changesFrom, $later)) {
                $this->refuse($problem, 'start_date');
            }

            if ($isMoving) {
                $first->update(['starts_on' => $staff->start_date]);
            }
        }
    }

    private function stopPay(Staff $staff, int $locationId): void
    {
        $tomorrow = today()->toImmutable()->addDay();
        $lines = $staff->payHistory()->where('location_id', $locationId)->with('payType')->get();
        $current = $lines->last(fn (StaffPayType $line) => $line->starts_on->lt($tomorrow));
        $staff->payHistory()->where('location_id', $locationId)->whereDate('starts_on', '>=', $tomorrow)->delete();

        if (! $current?->payType) {
            return;
        }

        $staff->payHistory()->create(['location_id' => $locationId, 'pay_type_id' => null, 'starts_on' => $tomorrow]);
        ChangeLog::record($staff, 'pay stopped', ['pay_type' => $current->payType->name], ['pay_type' => null, 'starts_on' => $tomorrow->toDateString()]);
        $this->clearPartMonthSalaries($staff, $locationId, $tomorrow, null);
    }

    /**
     * Put someone on a pay type at its location until their next change there, or correct the line that starts on the same day.
     * It can start on any day. PayService asks the owner for a salary or overtime it can't split.
     */
    public function changePayType(Staff $staff, PayType $payType, CarbonImmutable $startsOn): void
    {
        $history = $staff->payHistory()->where('location_id', $payType->location_id)->with('payType')->get();
        $previous = $history->last(fn (StaffPayType $line) => $line->starts_on->lt($startsOn));
        $sameDay = $history->first(fn (StaffPayType $line) => $line->starts_on->isSameDay($startsOn));
        $next = $history->first(fn (StaffPayType $line) => $line->starts_on->gt($startsOn));
        $replaced = $sameDay ?? $previous;

        if ($history->isNotEmpty() && ! $replaced) {
            $this->refuse("Pay history starts on {$history->firstOrFail()->starts_on->format('j M Y')}. Choose that day or later.");
        }

        if ($replaced?->pay_type_id === $payType->id) {
            $this->refuse('They are already on this pay type then.');
        }

        // Someone's first pay here changes nothing that was already paid.
        if ($history->isNotEmpty() && $problem = $this->payService->payChangeProblem($payType->location_id, $startsOn)) {
            $this->refuse($problem);
        }

        DB::transaction(function () use ($staff, $payType, $startsOn, $sameDay, $replaced, $next) {
            $line = $sameDay ?? $staff->payHistory()->make(['location_id' => $payType->location_id, 'starts_on' => $startsOn]);
            $line->fill(['pay_type_id' => $payType->id])->save();
            ChangeLog::record(
                $staff,
                $sameDay ? 'pay type corrected' : 'pay type changed',
                $replaced ? ['pay_type' => $replaced->payType?->name] : null,
                ['pay_type' => $payType->name, 'starts_on' => $startsOn->toDateString()],
            );
            $this->clearPartMonthSalaries($staff, $payType->location_id, $startsOn, $next?->starts_on);
        });

        $staff->unsetRelation('payHistory');
    }

    /**
     * Change what everyone on a pay type is paid from a day, or correct the amounts that start on the same day.
     *
     * @param  array<string, int|null>  $amounts  the PayRate::AMOUNTS values
     */
    public function setAmounts(PayType $payType, array $amounts, CarbonImmutable $startsOn): void
    {
        DB::transaction(function () use ($payType, $amounts, $startsOn) {
            // Until someone is on it, there is no history to keep.
            if (! $payType->staffLines()->exists()) {
                $payType->payRates()->delete();
            }

            $history = $payType->payRates()->get();
            $payType->setRelation('payRates', $history);

            if ($history->isNotEmpty() && $payType->rateOn($startsOn)?->only(PayRate::AMOUNTS) === $amounts) {
                return;
            }

            $previous = $history->last(fn (PayRate $rate) => $rate->starts_on->lt($startsOn));
            $sameDay = $history->first(fn (PayRate $rate) => $rate->starts_on->isSameDay($startsOn));

            if ($history->isNotEmpty() && ! $previous && ! $sameDay) {
                $this->refuse("The first amounts start on {$history->firstOrFail()->starts_on->format('j M Y')}. Choose that day or later.");
            }

            $this->refuseIfPaid($payType, $startsOn);
            $this->checkStartDate($previous, $amounts, $startsOn);
            $oldAmounts = ($sameDay ?? $previous)?->only(PayRate::AMOUNTS);

            $rate = $sameDay ?? $payType->payRates()->make(['starts_on' => $startsOn]);
            $rate->fill($amounts)->save();
            ChangeLog::record($rate, $sameDay ? 'pay corrected' : 'pay changed', $oldAmounts, [...$amounts, 'starts_on' => $startsOn->toDateString()]);

            if ($oldAmounts) {
                $this->carryForward($history->filter(fn (PayRate $rate) => $rate->starts_on->gt($startsOn)), $oldAmounts, $amounts);
            }
        });

        $payType->unsetRelation('payRates');
    }

    public function setPaidBreakMinutes(PayType $payType, int $minutes, CarbonImmutable $startsOn): void
    {
        $payType->load('paidBreakRules');
        $rules = $payType->paidBreakRules;

        if ($rules->isNotEmpty() && $payType->paidBreakMinutesOn($startsOn) === $minutes) {
            return;
        }

        $this->refuseIfPaid($payType, $startsOn, 'paid_break_starts_on');
        $old = $rules->isEmpty() ? null : ['paid_break_minutes' => $payType->paidBreakMinutesOn($startsOn)];
        $rule = $rules->first(fn (PaidBreakRule $rule) => $rule->starts_on->isSameDay($startsOn))
            ?? $payType->paidBreakRules()->make(['starts_on' => $startsOn]);
        $rule->fill(['paid_break_minutes' => $minutes])->save();

        ChangeLog::record($payType, 'paid break changed', $old, ['paid_break_minutes' => $minutes, 'starts_on' => $startsOn->toDateString()]);
        $payType->unsetRelation('paidBreakRules');
    }

    /**
     * Active staff on this pay type now or from a future date.
     *
     * @return list<string>
     */
    public function namesUsing(PayType $payType): array
    {
        return array_values(Staff::query()
            ->where('is_active', true)
            ->with('payHistory.payType')
            ->orderBy('name')
            ->get()
            ->filter(fn (Staff $staff) => $staff->payTypeOn(today(), $payType->location_id)?->id === $payType->id
                || $staff->payHistory->contains(fn (StaffPayType $line) => $line->pay_type_id === $payType->id && $line->starts_on->isFuture()))
            ->pluck('name')
            ->all());
    }

    /**
     * Salaries the owner entered for part of a month, in the months this change affects.
     */
    private function clearPartMonthSalaries(Staff $staff, int $locationId, CarbonImmutable $from, ?CarbonImmutable $until): void
    {
        $salaries = PartMonthSalary::query()
            ->where('location_id', $locationId)
            ->where('staff_id', $staff->id)
            ->whereDate('month_starts_on', '>=', $from->startOfMonth())
            ->when($until, fn (Builder $query) => $query->whereDate('month_starts_on', '<=', $until))
            ->get();

        foreach ($salaries as $salary) {
            ChangeLog::record($staff, 'part month salary cleared', ['amount_pence' => $salary->amount_pence, 'month_starts_on' => $salary->month_starts_on->toDateString()], null, 'The pay type changed');
            $salary->delete();
        }
    }

    /**
     * Hourly rates can change on any day, contracted hours and overtime rates
     * on a Monday, and salary on the 1st of a month.
     *
     * @param  array<string, int|null>  $amounts
     */
    private function checkStartDate(?PayRate $previous, array $amounts, CarbonImmutable $startsOn): void
    {
        if (! $previous) {
            return;
        }

        $changed = fn (string $field) => $previous->getAttribute($field) !== $amounts[$field];

        $salaryIsWrong = $changed('yearly_salary_pence') && $startsOn->day !== 1;
        $weeklyIsWrong = ($changed('contracted_weekly_minutes') || $changed('overtime_rate_pence')) && ! $startsOn->isMonday();

        if ($changed('yearly_salary_pence') && $weeklyIsWrong) {
            $this->refuse('Salary changes start on the 1st of a month, and contracted hours and overtime rates on a Monday. Save them as two changes.');
        }

        if ($salaryIsWrong) {
            $this->refuse('A new salary must start on the 1st of a month.');
        }

        if ($weeklyIsWrong) {
            $this->refuse('New contracted hours or overtime rates must start on a Monday.');
        }
    }

    /**
     * A change added before one already planned lasts until that same amount
     * changes again, so pass it on to later lines that still have the old value.
     *
     * @param  iterable<PayRate>  $later
     * @param  array<string, mixed>  $oldAmounts
     * @param  array<string, int|null>  $amounts
     */
    private function carryForward(iterable $later, array $oldAmounts, array $amounts): void
    {
        $changedFields = array_filter(PayRate::AMOUNTS, fn (string $field) => $oldAmounts[$field] !== $amounts[$field]);

        foreach ($later as $rate) {
            $changedFields = array_filter($changedFields, fn (string $field) => $rate->getAttribute($field) === $oldAmounts[$field]);

            if ($changedFields === []) {
                return;
            }

            $before = $rate->only($changedFields);
            $rate->fill(array_intersect_key($amounts, array_flip($changedFields)))->save();
            ChangeLog::record($rate, 'pay updated by an earlier change', $before, $rate->only($changedFields));
        }
    }

    /**
     * A pay type nobody is on has never been part of a payroll.
     */
    private function refuseIfPaid(PayType $payType, CarbonImmutable $startsOn, string $field = 'starts_on'): void
    {
        if ($payType->staffLines()->exists() && $problem = $this->payService->payChangeProblem($payType->location_id, $startsOn)) {
            $this->refuse($problem, $field);
        }
    }

    private function refuse(string $message, string $field = 'starts_on'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
