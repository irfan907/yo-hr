<?php

namespace App\Enums;

enum PayKind: string
{
    case Hourly = 'hourly';
    case FixedSalary = 'fixed_salary';
    case SalaryOvertime = 'salary_overtime';

    public function label(): string
    {
        return match ($this) {
            self::Hourly => 'Hourly',
            self::FixedSalary => 'Fixed salary',
            self::SalaryOvertime => 'Salary + overtime',
        };
    }

    /**
     * The amounts a pay type of this kind needs, as columns on pay_rates.
     *
     * @return list<string>
     */
    public function amounts(): array
    {
        return match ($this) {
            self::Hourly => ['hourly_rate_pence'],
            self::FixedSalary => ['yearly_salary_pence'],
            self::SalaryOvertime => ['yearly_salary_pence', 'contracted_weekly_minutes', 'overtime_rate_pence'],
        };
    }
}
