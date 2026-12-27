<?php

namespace Database\Seeders;

use App\Enums\PayKind;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\OffDay;
use App\Models\PayRate;
use App\Models\RotaWeek;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Models\User;
use App\Modules\Attendance\RecordService;
use App\Modules\Attendance\RequestService;
use App\Modules\Pay\PayService;
use App\Modules\Staff\StaffLoginService;
use App\Modules\Staff\StaffService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Made-up data for a test copy, with dates around today: php artisan db:seed DemoSeeder
 * It only adds data, so anything already there stays as it is.
 */
class DemoSeeder extends Seeder
{
    use WithoutModelEvents;

    private const OWNER_EMAIL = 'owner@example.com';

    /** For the made-up owner and for every made-up person in the staff app. */
    private const PASSWORD = 'password';

    /** Older weeks are fully approved. Last week still has things for the owner to check. */
    private const PAST_WEEKS = 4;

    private const MONDAY_TO_FRIDAY = [0, 1, 2, 3, 4];

    private CarbonImmutable $thisMonday;

    private Location $highStreet;

    private Location $stationRoad;

    public function __construct(
        private StaffService $staffService,
        private StaffLoginService $loginService,
        private RecordService $recordService,
        private RequestService $requestService,
        private PayService $payService,
    ) {}

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Test data can’t be added to the live copy.');
        }

        if (Staff::query()->where('email', 'sam.shaw@example.com')->exists()) {
            $this->command->warn('The test data is already here, so nothing was added.');

            return;
        }

        DB::transaction(function () {
            $this->thisMonday = CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY);

            // There is only ever one owner.
            if (User::query()->doesntExist()) {
                User::factory()->create(['name' => 'Test Owner', 'email' => self::OWNER_EMAIL, 'password' => Hash::make(self::PASSWORD)]);
            }

            $this->addLocations();
            $staff = $this->addStaff();
            $this->loginService->setKioskMode($staff['Morgan Miles'], true);
            $this->addManager($staff['Morgan Miles']);
            $this->addRota($staff);
            $this->addAttendance();
            $this->addThingsToCheck($staff);
            $this->approveOlderWeeks($staff['Morgan Miles']);
            $this->addSomeoneAtWork($staff['Casey Brown']);
        });
    }

    /**
     * An admin login that opens High Street only, for trying what a manager sees.
     */
    private function addManager(Staff $staff): void
    {
        if (User::query()->where('email', $staff->email)->doesntExist()) {
            User::factory()->manager($this->highStreet)->managesPay()->create([
                'name' => $staff->name,
                'email' => $staff->email,
                'staff_id' => $staff->id,
                'password' => Hash::make(self::PASSWORD),
            ]);
        }
    }

    private function addLocations(): void
    {
        $this->highStreet = Location::query()->create(['name' => 'High Street', 'address' => '1 High Street, London', 'latitude' => 51.508039, 'longitude' => -0.128069]);
        $this->stationRoad = Location::query()->create(['name' => 'Station Road', 'address' => '2 Station Road, London', 'latitude' => 51.530, 'longitude' => -0.123]);
    }

    /**
     * @return array<string, Staff> by name
     */
    private function addStaff(): array
    {
        $startedOn = CarbonImmutable::today()->startOfMonth()->subMonths(2);
        $noAmounts = array_fill_keys(PayRate::AMOUNTS, null);
        $payTypes = [];

        foreach ([
            [$this->highStreet, 'Team member', PayKind::Hourly, 0, ['hourly_rate_pence' => 1250]],
            [$this->highStreet, 'Barista', PayKind::Hourly, 0, ['hourly_rate_pence' => 1275]],
            [$this->highStreet, 'Senior barista, 30 minutes paid break', PayKind::Hourly, 30, ['hourly_rate_pence' => 1450]],
            [$this->highStreet, 'Manager', PayKind::SalaryOvertime, 0, ['yearly_salary_pence' => 3200000, 'contracted_weekly_minutes' => 2400, 'overtime_rate_pence' => 1800]],
            [$this->stationRoad, 'Senior barista', PayKind::Hourly, 0, ['hourly_rate_pence' => 1500]],
            [$this->stationRoad, 'Night porter', PayKind::Hourly, 0, ['hourly_rate_pence' => 1525]],
            [$this->stationRoad, 'Covering manager', PayKind::Hourly, 0, ['hourly_rate_pence' => 1800]],
            [$this->stationRoad, 'Office', PayKind::FixedSalary, 0, ['yearly_salary_pence' => 2900000]],
        ] as [$location, $name, $kind, $breakMinutes, $amounts]) {
            $payTypes[] = $payType = $location->payTypes()->create(['name' => $name, 'kind' => $kind]);
            $this->staffService->setAmounts($payType, [...$noAmounts, ...$amounts], $startedOn);
            $this->staffService->setPaidBreakMinutes($payType, $breakMinutes, $startedOn);
        }

        [$teamMember, $barista, $seniorBarista, $manager, $seniorBaristaAtStation, $nightPorter, $coveringManager, $office] = $payTypes;
        // Each works at the locations of their pay types.
        $people = [
            ['Sam Shaw', 'Barista', [$barista]],
            ['Priya Patel', 'Barista', [$seniorBarista, $seniorBaristaAtStation]],
            ['Morgan Miles', 'Manager', [$manager, $coveringManager]],
            ['Alex Reed', 'Office manager', [$office]],
            ['Jordan Lee', 'Night porter', [$nightPorter]],
            ['Casey Brown', 'Kitchen assistant', [$teamMember]],
        ];
        $staff = [];
        $logins = [];

        foreach ($people as [$name, $role, $theirPayTypes]) {
            $person = $this->staffService->add([
                'name' => $name,
                'email' => Str::slug($name, '.').'@example.com',
                'job_role' => $role,
                'start_date' => $startedOn,
            ], $theirPayTypes);
            $person->forceFill(['password' => Hash::make(self::PASSWORD), 'joined_at' => $startedOn])->save();
            $logins[] = [$name, $person->email, $this->loginService->createPin($person)];
            $staff[$name] = $person;
        }

        // Someone who hasn't started or been invited yet.
        $this->staffService->add([
            'name' => 'Robin Hart',
            'email' => 'robin.hart@example.com',
            'job_role' => 'Barista',
            'start_date' => $this->thisMonday->addWeek(),
        ], [$teamMember]);

        $this->command->table(['Staff', 'Email for the app', 'Kiosk PIN'], $logins);

        return $staff;
    }

    /**
     * The same rota every week, published up to next week, with drafts for the week after.
     *
     * @param  array<string, Staff>  $staff
     */
    private function addRota(array $staff): void
    {
        $rota = [
            // Days count from Monday, which is 0.
            ['Sam Shaw', $this->highStreet, self::MONDAY_TO_FRIDAY, '08:00', '16:00'],
            ['Priya Patel', $this->highStreet, [1, 2, 3], '10:00', '18:00'],
            ['Priya Patel', $this->stationRoad, [4, 5], '10:00', '18:00'],
            ['Morgan Miles', $this->highStreet, self::MONDAY_TO_FRIDAY, '09:00', '17:30'],
            ['Alex Reed', $this->stationRoad, self::MONDAY_TO_FRIDAY, '08:30', '16:30'],
            ['Jordan Lee', $this->stationRoad, [2, 3, 4, 5, 6], '22:00', '06:00'],
        ];

        foreach (range(-self::PAST_WEEKS, 2) as $weekNumber) {
            $monday = $this->thisMonday->addWeeks($weekNumber);
            $publishedAt = $weekNumber < 2 ? $monday->subWeeks(2)->min(now()) : null;

            if ($publishedAt) {
                foreach ([$this->highStreet, $this->stationRoad] as $location) {
                    RotaWeek::query()->create(['location_id' => $location->id, 'starts_on' => $monday, 'published_at' => $publishedAt]);
                }
            }

            foreach ($rota as [$name, $location, $days, $start, $end]) {
                foreach ($days as $dayNumber) {
                    $day = $monday->addDays($dayNumber);
                    $this->addShift($staff[$name], $location, $day, $day->setTimeFromTimeString($start), $day->addDays($end < $start ? 1 : 0)->setTimeFromTimeString($end), $publishedAt);
                }
            }
        }

        foreach ([$this->highStreet, $this->stationRoad] as $location) {
            OffDay::query()->create(['location_id' => $location->id, 'staff_id' => $staff['Priya Patel']->id, 'day' => $this->thisMonday->addWeek()]);
        }
    }

    private function addShift(Staff $staff, Location $location, CarbonImmutable $day, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?CarbonImmutable $publishedAt): Shift
    {
        return Shift::query()->create([
            'staff_id' => $staff->id,
            'location_id' => $location->id,
            'day' => $day,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'planned_break_minutes' => 30,
            'published_at' => $publishedAt,
            // Nobody needs a reminder about a made-up shift that has already started.
            'start_reminded_at' => $startsAt->isPast() ? now() : null,
        ]);
    }

    /**
     * Everyone is on time for every shift so far, and still at work if it hasn't finished.
     */
    private function addAttendance(): void
    {
        Shift::query()->where('starts_at', '<=', now()->utc())->orderBy('starts_at')->get()->each($this->addRecord(...));
    }

    private function addRecord(Shift $shift): AttendanceRecord
    {
        $isFinished = $shift->ends_at->isPast();
        $record = AttendanceRecord::query()->create([
            ...$shift->only(['staff_id', 'location_id', 'day']),
            'shift_id' => $shift->id,
            'is_open' => $isFinished ? null : true,
            'clocked_in_at' => $shift->starts_at,
            'clocked_out_at' => $isFinished ? $shift->ends_at : null,
            'clock_in_distance_metres' => 12,
            'clock_out_distance_metres' => $isFinished ? 18 : null,
        ]);
        $breakStart = $shift->starts_at->addMinutes(intdiv($shift->lengthMinutes(), 2));

        if ($breakStart->addMinutes(30)->isPast()) {
            $record->breaks()->create(['started_at' => $breakStart, 'ended_at' => $breakStart->addMinutes(30)]);
        }

        return $record;
    }

    /**
     * One of each problem last week, so every message and button can be tried.
     *
     * @param  array<string, Staff>  $staff
     */
    private function addThingsToCheck(array $staff): void
    {
        $monday = $this->thisMonday->subWeek();
        ['Sam Shaw' => $sam, 'Priya Patel' => $priya, 'Morgan Miles' => $morgan, 'Alex Reed' => $alex, 'Jordan Lee' => $jordan] = $staff;

        $late = $this->recordOn($sam, $monday);
        $late->update(['clocked_in_at' => $late->clocked_in_at->addMinutes(20)]);

        $this->recordOn($sam, $monday->addDay())->update(['clocked_out_at' => null, 'clock_out_distance_metres' => null]);
        $this->ask($sam, RequestType::ForgotClockOut, $monday->addDay(), '16:05', 'My phone ran out of battery.');

        $early = $this->recordOn($sam, $monday->addDays(2));
        $early->update(['clocked_in_at' => $early->clocked_in_at->subMinutes(12)]);

        AttendanceRecord::query()->create([
            'staff_id' => $sam->id,
            'location_id' => $this->highStreet->id,
            'day' => $monday->addDays(6),
            'clocked_in_at' => $monday->addDays(6)->setTime(12, 0),
            'clocked_out_at' => $monday->addDays(6)->setTime(15, 0),
        ]);

        $this->recordOn($priya, $monday->addDay())->breaks()->delete();

        // Absent on two days, and says one of them is a mistake.
        foreach ([3, 5] as $dayNumber) {
            $missed = $this->recordOn($priya, $monday->addDays($dayNumber));
            $missed->breaks()->delete();
            $missed->delete();
        }

        $this->ask($priya, RequestType::ForgotClockIn, $monday->addDays(3), '10:00', 'I was in all day but forgot to clock in.');

        $finishedLate = $this->recordOn($morgan, $monday->addDays(2));
        $finishedLate->update(['clocked_out_at' => $finishedLate->clocked_out_at?->addHours(2)]);

        $leftEarly = $this->recordOn($alex, $monday->addDays(4));
        $leftEarly->update(['clocked_out_at' => $leftEarly->clocked_out_at?->subMinutes(45)]);
        $this->ask($alex, RequestType::BreakWrong, $monday->addDay(), null, 'I only took 15 minutes.');

        $this->recordOn($jordan, $monday->addDays(3))->update(['is_clock_out_provisional' => true, 'clock_out_distance_metres' => 340]);
        $this->ask($jordan, RequestType::LocationClockOut, $monday->addDays(3), '06:00', 'The app couldn’t find me in the basement.');

        // Already answered, so it shows in the app's list.
        $answered = $this->recordOn($sam, $monday->subWeek());
        StaffRequest::query()->create([
            'staff_id' => $sam->id,
            'attendance_record_id' => $answered->id,
            'type' => RequestType::Other,
            'day' => $answered->day,
            'message' => 'Can you check my hours for this day?',
            'status' => RequestStatus::Accepted,
            'owner_note' => 'Checked, they are right.',
            'answered_at' => $answered->day->addDay()->setTime(9, 0),
        ]);
    }

    private function approveOlderWeeks(Staff $manager): void
    {
        $lastMonday = $this->thisMonday->subWeek();
        $overtimeWeek = $lastMonday->subWeek();
        $longDay = $this->recordOn($manager, $overtimeWeek->addDay());
        $longDay->update(['clocked_out_at' => $longDay->clocked_out_at?->addMinutes(90)]);

        AttendanceRecord::query()->whereDate('day', '<', $lastMonday)->orderBy('id')->get()->each(fn (AttendanceRecord $record) => $this->recordService->approve($record));
        $this->payService->approveOvertime($this->highStreet, $manager, $overtimeWeek, 90);
    }

    /**
     * So the Today page is never empty, whatever the time or day.
     */
    private function addSomeoneAtWork(Staff $staff): void
    {
        $startsAt = CarbonImmutable::now()->startOfHour()->subHours(2);

        $this->addRecord($this->addShift($staff, $this->highStreet, $startsAt->startOfDay(), $startsAt, $startsAt->addHours(6), $startsAt->subWeek()));
    }

    private function recordOn(Staff $staff, CarbonImmutable $day): AttendanceRecord
    {
        return AttendanceRecord::query()->where('staff_id', $staff->id)->whereDate('day', $day)->firstOrFail();
    }

    private function ask(Staff $staff, RequestType $type, CarbonImmutable $day, ?string $time, string $message): void
    {
        $this->requestService->send($staff, ['type' => $type, 'day' => $day->toDateString(), 'time' => $time, 'message' => $message]);
    }
}
