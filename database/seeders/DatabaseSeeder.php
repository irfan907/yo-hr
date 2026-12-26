<?php

namespace Database\Seeders;

use App\Enums\PayKind;
use App\Models\Location;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\User;
use App\Modules\Staff\StaffService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        User::factory()->create([
            'name' => 'Test Owner',
            'email' => 'owner@example.com',
        ]);

        $this->addMadeUpBusiness(app(StaffService::class));
    }

    /**
     * Made-up people for the test copy only.
     */
    private function addMadeUpBusiness(StaffService $staffService): void
    {
        $highStreet = Location::query()->create(['name' => 'High Street', 'address' => '1 High Street, London', 'latitude' => 51.508039, 'longitude' => -0.128069]);
        $stationRoad = Location::query()->create(['name' => 'Station Road', 'address' => '2 Station Road, London', 'latitude' => 51.530, 'longitude' => -0.123]);

        $payTypes = [];

        foreach ([['Hourly, unpaid breaks', PayKind::Hourly, 0], ['Hourly, 30 minutes paid break', PayKind::Hourly, 30], ['Manager', PayKind::SalaryOvertime, 0]] as [$name, $kind, $breakMinutes]) {
            $payTypes[] = $payType = PayType::query()->create(['name' => $name, 'kind' => $kind]);
            $staffService->setPaidBreakMinutes($payType, $breakMinutes, CarbonImmutable::parse('2026-01-01'));
        }

        $noAmounts = array_fill_keys(PayRate::PAY_FIELDS, null);
        $people = [
            ['Sam Shaw', 'Barista', [$highStreet->id], ['pay_type_id' => $payTypes[0]->id, 'hourly_rate_pence' => 1275]],
            ['Priya Patel', 'Barista', [$highStreet->id, $stationRoad->id], ['pay_type_id' => $payTypes[1]->id, 'hourly_rate_pence' => 1450]],
            ['Morgan Miles', 'Manager', [$highStreet->id, $stationRoad->id], ['pay_type_id' => $payTypes[2]->id, 'yearly_salary_pence' => 3200000, 'contracted_weekly_minutes' => 2400, 'overtime_rate_pence' => 1800]],
        ];

        foreach ($people as [$name, $role, $locationIds, $pay]) {
            $staffService->add([
                'name' => $name,
                'email' => Str::slug($name, '.').'@example.com',
                'job_role' => $role,
                'start_date' => CarbonImmutable::parse('2026-01-01'),
            ], $locationIds, [...$noAmounts, ...$pay]);
        }
    }
}
