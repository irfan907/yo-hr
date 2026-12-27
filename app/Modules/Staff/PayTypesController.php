<?php

namespace App\Modules\Staff;

use App\Enums\PayKind;
use App\Http\Controllers\Controller;
use App\Models\PaidBreakRule;
use App\Models\PayRate;
use App\Models\PayType;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PayTypesController extends Controller
{
    public function __construct(private StaffService $staffService) {}

    public function index(): Response
    {
        return Inertia::render('staff/pay-types', [
            'payTypes' => PayType::query()
                ->with(['paidBreakRules', 'payRates'])
                ->withExists('staffLines')
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->get()
                ->map(fn (PayType $payType) => [
                    'id' => $payType->id,
                    'name' => $payType->name,
                    'kind' => $payType->kind->value,
                    'kind_label' => $payType->kind->label(),
                    'is_active' => $payType->is_active,
                    'is_assigned' => (bool) $payType->getAttribute('staff_lines_exists'),
                    'rate' => $payType->rateOn(today())?->only(PayRate::AMOUNTS),
                    'rates' => $payType->payRates->map(fn (PayRate $rate) => [
                        ...$rate->only(PayRate::AMOUNTS),
                        'starts_on' => $rate->starts_on->toDateString(),
                    ]),
                    'paid_break_minutes' => $payType->paidBreakMinutesOn(today()),
                    'paid_break_rules' => $payType->paidBreakRules->map(fn (PaidBreakRule $rule) => [
                        'starts_on' => $rule->starts_on->toDateString(),
                        'paid_break_minutes' => $rule->paid_break_minutes,
                    ]),
                    'used_by' => $this->staffService->namesUsing($payType),
                ]),
            'kinds' => array_map(fn (PayKind $kind) => ['value' => $kind->value, 'label' => $kind->label(), 'amounts' => $kind->amounts()], PayKind::cases()),
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayType($request);
        $amounts = $this->validateAmounts($request, PayKind::from($validated['kind']));

        DB::transaction(function () use ($validated, $amounts) {
            $payType = PayType::query()->create(['name' => $validated['name'], 'kind' => $validated['kind']]);
            $this->staffService->setAmounts($payType, $amounts, today()->toImmutable());
            $this->staffService->setPaidBreakMinutes($payType, (int) $validated['paid_break_minutes'], today()->toImmutable());
        });

        return $this->backToList('Pay type added.');
    }

    public function update(Request $request, PayType $payType): RedirectResponse
    {
        $validated = $this->validatePayType($request, $payType);

        if ($validated['kind'] !== $payType->kind->value && $payType->staffLines()->exists()) {
            throw ValidationException::withMessages(['kind' => 'The kind cannot change because this pay type has been assigned to someone.']);
        }

        $amounts = $this->validateAmounts($request, PayKind::from($validated['kind']));

        DB::transaction(function () use ($payType, $validated, $amounts) {
            $payType->update(['name' => $validated['name'], 'kind' => $validated['kind']]);
            $this->staffService->setAmounts($payType, $amounts, CarbonImmutable::parse($validated['starts_on']));
            $this->staffService->setPaidBreakMinutes(
                $payType,
                (int) $validated['paid_break_minutes'],
                CarbonImmutable::parse($validated['paid_break_starts_on']),
            );
        });

        return $this->backToList('Pay type saved.');
    }

    public function updateStatus(Request $request, PayType $payType): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $names = $this->staffService->namesUsing($payType);

        if (! $validated['is_active'] && $names !== []) {
            throw ValidationException::withMessages(['is_active' => 'This pay type is in use by '.implode(', ', $names).'. Move them to another pay type first.']);
        }

        $payType->update($validated);

        return $this->backToList($payType->is_active ? 'Pay type activated.' : 'Pay type deactivated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayType(Request $request, ?PayType $payType = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique(PayType::class)->ignore($payType)],
            'kind' => ['required', Rule::enum(PayKind::class)],
            'paid_break_minutes' => ['required', 'integer', 'between:0,480'],
            'starts_on' => [Rule::requiredIf($payType !== null), 'date_format:Y-m-d'],
            'paid_break_starts_on' => [Rule::requiredIf($payType !== null), 'date_format:Y-m-d'],
        ]);
    }

    /**
     * Turn the amounts typed in pounds and hours into pence and minutes,
     * keeping only the ones this kind of pay needs.
     *
     * @return array<string, int|null> the PayRate::AMOUNTS values
     */
    private function validateAmounts(Request $request, PayKind $kind): array
    {
        $rules = fn (string $amount, int $max) => in_array($amount, $kind->amounts())
            ? ['required', 'numeric', 'decimal:0,2', 'gt:0', "max:{$max}"]
            : ['exclude'];

        $typed = $request->validate([
            'hourly_rate' => $rules('hourly_rate_pence', 1000),
            'yearly_salary' => $rules('yearly_salary_pence', 1000000),
            'contracted_hours' => $rules('contracted_weekly_minutes', 168),
            'overtime_rate' => $rules('overtime_rate_pence', 1000),
        ]);
        $convert = fn (string $field, int $multiplier) => isset($typed[$field]) ? (int) round((float) $typed[$field] * $multiplier) : null;

        return [
            'hourly_rate_pence' => $convert('hourly_rate', 100),
            'yearly_salary_pence' => $convert('yearly_salary', 100),
            'contracted_weekly_minutes' => $convert('contracted_hours', 60),
            'overtime_rate_pence' => $convert('overtime_rate', 100),
        ];
    }

    private function backToList(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('pay-types.index');
    }
}
