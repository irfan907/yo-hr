<?php

namespace App\Modules\Staff;

use App\Enums\PayKind;
use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\PaidBreakRule;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\User;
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

    public function index(Location $location): Response
    {
        return Inertia::render('staff/pay-types', [
            'payTypes' => $location->payTypes()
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
                    'is_own' => $payType->staffLines()->where('staff_id', User::current()->ownStaffId() ?? 0)->exists(),
                    'used_by' => $this->staffService->namesUsing($payType),
                ]),
            // To copy from, unless this location already has one with that name.
            'elsewhere' => PayType::query()
                ->whereNot('location_id', $location->id)
                ->whereIn('location_id', User::current()->openLocations()->select('id'))
                ->where('is_active', true)
                ->whereNotIn('name', $location->payTypes()->select('name'))
                ->with(['location', 'payRates'])
                ->orderBy('name')
                ->get()
                ->map(fn (PayType $payType) => [
                    ...$payType->only(['id', 'name']),
                    'location' => $payType->location->name,
                    'currency' => $payType->location->currency->value,
                    'rate' => $payType->rateOn(today())?->only(PayRate::AMOUNTS),
                ]),
            'kinds' => array_map(fn (PayKind $kind) => ['value' => $kind->value, 'label' => $kind->label(), 'amounts' => $kind->amounts()], PayKind::cases()),
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request, Location $location): RedirectResponse
    {
        $validated = $this->validatePayType($request, $location);
        $amounts = $this->validateAmounts($request, PayKind::from($validated['kind']));

        DB::transaction(function () use ($location, $validated, $amounts) {
            $payType = $location->payTypes()->create(['name' => $validated['name'], 'kind' => $validated['kind']]);
            $this->staffService->setAmounts($payType, $amounts, today()->toImmutable());
            $this->staffService->setPaidBreakMinutes($payType, (int) $validated['paid_break_minutes'], today()->toImmutable());
        });

        return $this->backToList($location, 'Pay type added.');
    }

    /**
     * Start with the same amounts another location has today. After that the two are separate.
     */
    public function copy(Request $request, Location $location): RedirectResponse
    {
        $id = $request->validate(['pay_type_id' => ['required', 'integer']], attributes: ['pay_type_id' => 'pay type'])['pay_type_id'];
        $original = PayType::query()
            ->whereIn('location_id', User::current()->openLocations()->select('id'))
            ->with(['payRates', 'paidBreakRules'])
            ->whereKey($id)
            ->firstOrFail();
        $problem = match (true) {
            $location->payTypes()->where('name', $original->name)->exists() => 'This location already has a pay type with this name.',
            $original->payRates->isEmpty() => 'This pay type has no amounts to copy.',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['pay_type_id' => $problem]);
        }

        DB::transaction(function () use ($location, $original) {
            $today = today()->toImmutable();
            $payType = $location->payTypes()->create($original->only(['name', 'kind']));
            $this->staffService->setAmounts($payType, $original->rateOn($today)?->only(PayRate::AMOUNTS) ?? [], $today);
            $this->staffService->setPaidBreakMinutes($payType, $original->paidBreakMinutesOn($today), $today);
        });

        return $this->backToList($location, 'Pay type copied.');
    }

    public function update(Request $request, Location $location, PayType $payType): RedirectResponse
    {
        // Changing what it pays would change a manager's own pay.
        abort_if($payType->staffLines()->where('staff_id', User::current()->ownStaffId() ?? 0)->exists(), 403, 'You are on this pay type yourself. Ask the owner to change it.');
        $validated = $this->validatePayType($request, $location, $payType);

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

        return $this->backToList($location, 'Pay type saved.');
    }

    public function updateStatus(Request $request, Location $location, PayType $payType): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $names = $this->staffService->namesUsing($payType);

        if (! $validated['is_active'] && $names !== []) {
            throw ValidationException::withMessages(['is_active' => 'This pay type is in use by '.implode(', ', $names).'. Move them to another pay type first.']);
        }

        $payType->update($validated);

        return $this->backToList($location, $payType->is_active ? 'Pay type activated.' : 'Pay type deactivated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayType(Request $request, Location $location, ?PayType $payType = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique(PayType::class)->where('location_id', $location->id)->ignore($payType)],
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

    private function backToList(Location $location, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('pay-types.index', $location);
    }
}
