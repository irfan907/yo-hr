<?php

namespace App\Modules\Pay;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Hours and pay for a week or month, opened from Attendance.
 */
class PayController extends Controller
{
    public function __construct(private PayService $payService) {}

    public function index(Request $request): Response
    {
        [$from, $to, $isMonth] = $this->period($request);

        return Inertia::render('pay/index', [
            'period' => [
                'type' => $isMonth ? 'month' : 'week',
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'previous' => ($isMonth ? $from->subMonth() : $from->subWeek())->toDateString(),
                'next' => ($isMonth ? $from->addMonth() : $from->addWeek())->toDateString(),
            ],
            ...$this->payService->totals($from, $to, $isMonth),
        ]);
    }

    public function approveOvertime(Request $request, Staff $staff): RedirectResponse
    {
        $validated = $request->validate([
            'week' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['required', 'integer', 'between:0,10080'],
        ]);
        $monday = CarbonImmutable::parse($validated['week'])->startOfWeek(CarbonImmutable::MONDAY);
        $this->payService->approveOvertime($staff, $monday, (int) $validated['minutes']);
        Inertia::flash('toast', ['type' => 'success', 'message' => $validated['minutes'] ? 'Overtime approved.' : 'No overtime approved.']);

        return back();
    }

    public function updatePartMonth(Request $request, Staff $staff): RedirectResponse
    {
        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'between:0,1000000'],
        ]);
        $this->payService->setPartMonthSalary($staff, CarbonImmutable::parse($validated['month']), (int) round((float) $validated['amount'] * 100));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Salary saved.']);

        return back();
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
