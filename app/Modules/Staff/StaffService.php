<?php

namespace App\Modules\Staff;

use App\Models\ChangeLog;
use App\Models\PaidBreakRule;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffService
{
    /**
     * @param  array<string, mixed>  $details
     * @param  list<int>  $locationIds
     * @param  array<string, int|null>  $pay
     */
    public function add(array $details, array $locationIds, array $pay): Staff
    {
        return DB::transaction(function () use ($details, $locationIds, $pay) {
            $staff = Staff::query()->create($details);
            $staff->locations()->sync($locationIds);
            $this->changePay($staff, $pay, $staff->start_date);

            return $staff;
        });
    }

    /**
     * Add a line to the pay history, or correct the line that starts on the same day.
     *
     * @param  array<string, int|null>  $pay  the PayRate::PAY_FIELDS values
     */
    public function changePay(Staff $staff, array $pay, CarbonImmutable $startsOn): PayRate
    {
        return DB::transaction(function () use ($staff, $pay, $startsOn) {
            $history = $staff->payRates()->get();
            $previous = $history->last(fn (PayRate $rate) => $rate->starts_on->lt($startsOn));
            $sameDay = $history->first(fn (PayRate $rate) => $rate->starts_on->isSameDay($startsOn));
            $later = $history->filter(fn (PayRate $rate) => $rate->starts_on->gt($startsOn));

            if ($history->isNotEmpty() && ! $previous && ! $sameDay) {
                $this->refuse("Pay history starts on {$history->first()->starts_on->format('j M Y')}. Choose that day or later.");
            }

            $this->checkStartDate($previous, $pay, $startsOn);

            $replaced = $sameDay ?? $previous;
            $oldPay = $replaced?->only(PayRate::PAY_FIELDS);

            if ($later->isNotEmpty() && $oldPay && $oldPay['pay_type_id'] !== $pay['pay_type_id']) {
                $this->refuse("Another change is already planned from {$later->first()->starts_on->format('j M Y')}. A new pay type must start after it.");
            }

            $rate = $sameDay ?? $staff->payRates()->make(['starts_on' => $startsOn]);
            $rate->fill($pay)->save();
            ChangeLog::record($rate, $sameDay ? 'pay corrected' : 'pay changed', $oldPay, [...$pay, 'starts_on' => $startsOn->toDateString()]);

            if ($oldPay) {
                $this->carryForward($later, $oldPay, $pay);
            }

            $staff->unsetRelation('payRates');

            return $rate;
        });
    }

    public function setPaidBreakMinutes(PayType $payType, int $minutes, CarbonImmutable $startsOn): void
    {
        $payType->load('paidBreakRules');
        $rules = $payType->paidBreakRules;

        if ($rules->isNotEmpty() && $payType->paidBreakMinutesOn($startsOn) === $minutes) {
            return;
        }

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
            ->with('payRates')
            ->orderBy('name')
            ->get()
            ->filter(fn (Staff $staff) => $staff->payRateOn(today())?->pay_type_id === $payType->id
                || $staff->payRates->contains(fn (PayRate $rate) => $rate->pay_type_id === $payType->id && $rate->starts_on->isFuture()))
            ->pluck('name')
            ->all());
    }

    /**
     * Hourly rates can change on any day, contracted hours and overtime rates
     * on a Monday, and salary and pay type on the 1st of a month.
     *
     * @param  array<string, int|null>  $pay
     */
    private function checkStartDate(?PayRate $previous, array $pay, CarbonImmutable $startsOn): void
    {
        if (! $previous) {
            return;
        }

        $changed = fn (string $field) => $previous->getAttribute($field) !== $pay[$field];

        if ($changed('pay_type_id')) {
            if ($startsOn->day !== 1) {
                $this->refuse('A new pay type must start on the 1st of a month.');
            }

            return;
        }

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
     * @param  array<string, mixed>  $oldPay
     * @param  array<string, int|null>  $pay
     */
    private function carryForward(iterable $later, array $oldPay, array $pay): void
    {
        $changedFields = array_filter(PayRate::PAY_FIELDS, fn (string $field) => $oldPay[$field] !== $pay[$field]);

        foreach ($later as $rate) {
            $changedFields = array_filter($changedFields, fn (string $field) => $rate->getAttribute($field) === $oldPay[$field]);

            if ($changedFields === []) {
                return;
            }

            $before = $rate->only($changedFields);
            $rate->fill(array_intersect_key($pay, array_flip($changedFields)))->save();
            ChangeLog::record($rate, 'pay updated by an earlier change', $before, $rate->only($changedFields));
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['starts_on' => $message]);
    }
}
