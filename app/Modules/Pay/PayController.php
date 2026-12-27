<?php

namespace App\Modules\Pay;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\Staff;
use App\Modules\Attendance\AttendanceService;
use App\Modules\Attendance\KioskService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One location's hours and pay for a week or month.
 */
class PayController extends Controller
{
    public function __construct(private PayService $payService) {}

    public function index(Request $request, Location $location): Response
    {
        [$from, $to, $isMonth] = $this->period($request);
        $finalised = $this->payService->findFinalised($location, $from, $to);

        return Inertia::render('pay/index', [
            'period' => [
                'type' => $isMonth ? 'month' : 'week',
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'previous' => ($isMonth ? $from->subMonth() : $from->subWeek())->toDateString(),
                'next' => ($isMonth ? $from->addMonth() : $from->addWeek())->toDateString(),
            ],
            'currency' => $location->currency->value,
            // Once finalised, what was paid never changes, nor its currency.
            ...($finalised->totals ?? $this->payService->totals($location, $from, $to, $isMonth)),
            'has_ended' => $to->lt(today()),
            'finalised_on' => $finalised?->finalised_at->toDateString(),
        ]);
    }

    public function approveOvertime(Request $request, Location $location, Staff $staff): RedirectResponse
    {
        $this->refuseIfUnknown($location, $staff);
        $validated = $request->validate([
            'week' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['required', 'integer', 'between:0,10080'],
        ]);
        $monday = CarbonImmutable::parse($validated['week'])->startOfWeek(CarbonImmutable::MONDAY);
        $this->payService->approveOvertime($location, $staff, $monday, (int) $validated['minutes']);
        Inertia::flash('toast', ['type' => 'success', 'message' => $validated['minutes'] ? 'Overtime approved.' : 'No overtime approved.']);

        return back();
    }

    /**
     * Everyone has been paid for this week or month, so it is locked and its photos are no longer needed.
     */
    public function finalise(Request $request, Location $location, KioskService $kioskService): RedirectResponse
    {
        [$from, $to, $isMonth] = $this->period($request);
        $deleted = $this->payService->finalise($location, $from, $to, $isMonth, fn () => $kioskService->deletePhotos($location, $from, $to));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payroll finalised. '.($deleted === 1 ? '1 photo' : "{$deleted} photos").' deleted.']);

        return back();
    }

    /**
     * Unlock a finalised week or month to correct something in it.
     */
    public function undoFinalise(Request $request, Location $location): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Give a reason. It stays in the history.'])['reason'];
        [$from, $to] = $this->period($request);
        $payroll = $this->payService->findFinalised($location, $from, $to) ?? throw ValidationException::withMessages(['reason' => 'This payroll isn’t finalised.']);
        $this->payService->undoFinalise($payroll, $reason);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'You can change this payroll again.']);

        return back();
    }

    public function updatePartMonth(Request $request, Location $location, Staff $staff): RedirectResponse
    {
        $this->refuseIfUnknown($location, $staff);
        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'between:0,1000000'],
        ]);
        $this->payService->setPartMonthSalary($location, $staff, CarbonImmutable::parse($validated['month']), (int) round((float) $validated['amount'] * 100));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Salary saved.']);

        return back();
    }

    /**
     * A spreadsheet with the same totals as the page, and every record behind them.
     */
    public function export(Request $request, Location $location, AttendanceService $attendanceService): StreamedResponse
    {
        [$from, $to, $isMonth] = $this->period($request);
        $totals = $this->payService->findFinalised($location, $from, $to)->totals ?? $this->payService->totals($location, $from, $to, $isMonth);
        $sheets = [
            'Totals' => $this->totalsSheet($totals['currency'] ?? $location->currency->value, $totals['rows'], $totals['total_pence'], $isMonth),
            'Records' => $this->recordsSheet($location, $from, $to, $attendanceService),
        ];

        if ($totals['warnings']) {
            $sheets['Left out'] = [['Name', 'Why'], ...array_values(array_map(fn (array $warning) => [$warning['staff'], $warning['message']], $totals['warnings']))];
        }

        $name = Str::slug($location->name).($isMonth ? "-hours-and-pay-{$from->format('Y-m')}" : "-hours-and-pay-week-{$from->toDateString()}");

        return response()->streamDownload(
            fn () => print (Spreadsheet::create($sheets)),
            "{$name}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * @param  list<array{staff_id: int, staff: string, pay_type: string, kind: string, counted_minutes: int, overtime_minutes: int, hourly_rate_pence: int|null, yearly_salary_pence: int|null, overtime_rate_pence: int|null, salary_pence: int|null, overtime_pay_pence: int, total_pence: int}>  $rows
     * @return list<list<string|int|float|null>>
     */
    private function totalsSheet(string $currency, array $rows, int $totalPence, bool $isMonth): array
    {
        $money = fn (?int $pence) => $pence === null ? null : $pence / 100 + 0.0;
        $headings = ['Name', 'Pay type', 'Counted hours', 'Approved overtime hours', "Hourly rate ({$currency})", "Yearly salary ({$currency})", "Overtime rate ({$currency})", "Overtime pay ({$currency})", "Monthly salary ({$currency})", "Total ({$currency})"];
        $lines = array_map(fn (array $row) => [
            $row['staff'],
            $row['pay_type'],
            $this->hours($row['counted_minutes']),
            $this->hours($row['overtime_minutes']),
            $money($row['hourly_rate_pence']),
            $money($row['yearly_salary_pence']),
            $money($row['overtime_rate_pence']),
            $money($row['overtime_pay_pence']),
            $money($row['salary_pence']),
            $money($row['total_pence']),
        ], $rows);
        $sheet = [$headings, ...$lines, ['Total', ...array_fill(0, 8, null), $money($totalPence)]];

        // A week doesn't include monthly salaries, so it has no column for them.
        return $isMonth ? $sheet : array_map(fn (array $line) => [...array_slice($line, 0, 8), $line[9]], $sheet);
    }

    /**
     * @return list<list<string|int|float|null>>
     */
    private function recordsSheet(Location $location, CarbonImmutable $from, CarbonImmutable $to, AttendanceService $attendanceService): array
    {
        $time = fn (?CarbonImmutable $moment) => $moment?->format('Y-m-d H:i');

        return [
            ['Name', 'Location', 'Day', 'Planned start', 'Planned finish', 'Clock-in', 'Clock-out', 'Break minutes', 'Breaks', 'Counted hours', 'Status', 'Corrections'],
            ...array_values($this->payService->records($location, $from, $to)->map(fn (AttendanceRecord $record) => [
                $record->staff->name,
                $record->location->name,
                $record->day->toDateString(),
                $time($record->shift?->starts_at),
                $time($record->shift?->ends_at),
                $time($record->clocked_in_at),
                $time($record->clocked_out_at),
                $record->breakMinutes(),
                $record->breaks->map(fn ($break) => $break->started_at->format('H:i').' to '.($break->ended_at?->format('H:i') ?? '?'))->implode(', '),
                ($minutes = $this->payService->countedMinutes($record)) === null ? null : $this->hours($minutes),
                $attendanceService->status($record)->label(),
                $attendanceService->describeCorrections($record),
            ])->all()),
        ];
    }

    private function refuseIfUnknown(Location $location, Staff $staff): void
    {
        abort_unless(Staff::query()->knownAt($location)->whereKey($staff->id)->exists(), 404);
    }

    /**
     * 7h 36m is 7.6 hours, as payroll programs expect.
     */
    private function hours(int $minutes): float
    {
        return round($minutes / 60, 4) + 0.0;
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable, bool}
     */
    private function period(Request $request): array
    {
        $validated = $request->validate([
            'period' => ['nullable', Rule::in(['week', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = CarbonImmutable::parse($validated['date'] ?? today());

        return ($validated['period'] ?? 'month') === 'month'
            ? [$date->startOfMonth(), $date->endOfMonth()->startOfDay(), true]
            : [$date->startOfWeek(CarbonImmutable::MONDAY), $date->startOfWeek(CarbonImmutable::MONDAY)->addDays(6), false];
    }
}
