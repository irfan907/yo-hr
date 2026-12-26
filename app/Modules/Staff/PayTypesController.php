<?php

namespace App\Modules\Staff;

use App\Enums\PayKind;
use App\Http\Controllers\Controller;
use App\Models\PaidBreakRule;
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
                ->with('paidBreakRules')
                ->withExists('payRates')
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->get()
                ->map(fn (PayType $payType) => [
                    'id' => $payType->id,
                    'name' => $payType->name,
                    'kind' => $payType->kind->value,
                    'kind_label' => $payType->kind->label(),
                    'is_active' => $payType->is_active,
                    'is_assigned' => (bool) $payType->getAttribute('pay_rates_exists'),
                    'paid_break_minutes' => $payType->paidBreakMinutesOn(today()),
                    'paid_break_rules' => $payType->paidBreakRules->map(fn (PaidBreakRule $rule) => [
                        'starts_on' => $rule->starts_on->toDateString(),
                        'paid_break_minutes' => $rule->paid_break_minutes,
                    ]),
                    'used_by' => $this->staffService->namesUsing($payType),
                ]),
            'kinds' => array_map(fn (PayKind $kind) => ['value' => $kind->value, 'label' => $kind->label()], PayKind::cases()),
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayType($request);

        DB::transaction(function () use ($validated) {
            $payType = PayType::query()->create(['name' => $validated['name'], 'kind' => $validated['kind']]);
            $this->staffService->setPaidBreakMinutes($payType, (int) $validated['paid_break_minutes'], today()->toImmutable());
        });

        return $this->backToList('Pay type added.');
    }

    public function update(Request $request, PayType $payType): RedirectResponse
    {
        $validated = $this->validatePayType($request, $payType);

        if ($validated['kind'] !== $payType->kind->value && $payType->payRates()->exists()) {
            throw ValidationException::withMessages(['kind' => 'The kind cannot change because this pay type has been assigned to someone.']);
        }

        DB::transaction(function () use ($payType, $validated) {
            $payType->update(['name' => $validated['name'], 'kind' => $validated['kind']]);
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
            'paid_break_starts_on' => [Rule::requiredIf($payType !== null), 'date_format:Y-m-d'],
        ]);
    }

    private function backToList(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('pay-types.index');
    }
}
