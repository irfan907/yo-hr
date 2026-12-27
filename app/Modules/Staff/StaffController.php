<?php

namespace App\Modules\Staff;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Location;
use App\Models\PayRate;
use App\Models\PayType;
use App\Models\Shift;
use App\Models\Staff;
use App\Modules\Rota\RotaService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StaffController extends Controller
{
    public function __construct(private StaffService $staffService, private RotaService $rotaService, private StaffLoginService $loginService) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
        ]);
        $status = $filters['status'] ?? 'active';

        return Inertia::render('staff/index', [
            'staff' => Staff::query()
                ->with(['locations:id,name', 'payRates.payType'])
                ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->whereLike('name', "%{$search}%"))
                ->when($filters['location'] ?? null, fn (Builder $query, $location) => $query->whereRelation('locations', 'locations.id', $location))
                ->when($status !== 'all', fn (Builder $query) => $query->where('is_active', $status === 'active'))
                ->orderBy('name')
                ->get()
                ->map(fn (Staff $staff) => [
                    'id' => $staff->id,
                    'name' => $staff->name,
                    'job_role' => $staff->job_role,
                    'is_active' => $staff->is_active,
                    'locations' => $staff->locations->pluck('name'),
                    'pay_type' => $staff->payRateOn(today())?->payType->name,
                    'invite_status' => $staff->inviteStatus()->value,
                ]),
            'locations' => Location::query()->orderBy('name')->get(['id', 'name']),
            'filters' => [
                'search' => $filters['search'] ?? '',
                'location' => (string) ($filters['location'] ?? ''),
                'status' => $status,
            ],
            'hasStaff' => Staff::query()->exists(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('staff/form', [...$this->formOptions(), 'staff' => null, 'today' => today()->toDateString()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $details = $this->validateDetails($request);
        $pay = $this->validatePay($request);

        $staff = $this->staffService->add($details['staff'], $details['location_ids'], $pay);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Staff member added.']);

        return to_route('staff.edit', $staff);
    }

    public function edit(Staff $staff): Response
    {
        $staff->load(['locations', 'payRates.payType']);

        return Inertia::render('staff/form', [
            ...$this->formOptions($staff),
            'staff' => [
                ...$staff->only(['id', 'name', 'email', 'phone', 'job_role', 'is_active']),
                'start_date' => $staff->start_date->toDateString(),
                'left_on' => $staff->left_on?->toDateString(),
                'invite_status' => $staff->inviteStatus()->value,
                'can_use_kiosk_mode' => $staff->can_use_kiosk_mode,
                'has_kiosk_pin' => $staff->kiosk_pin_hash !== null,
                'location_ids' => $staff->locations->pluck('id'),
                'current_pay_id' => $staff->payRateOn(today())?->id,
                'future_shifts' => $this->rotaService->futureShifts($staff)->map(fn (Shift $shift) => [
                    'id' => $shift->id,
                    'day' => $shift->day->toDateString(),
                    'start' => $shift->starts_at->format('H:i'),
                    'end' => $shift->ends_at->format('H:i'),
                    'location' => $shift->location->name,
                ]),
                'pay_history' => $staff->payRates->reverse()->values()->map(fn (PayRate $rate) => [
                    ...$rate->only(['id', ...PayRate::PAY_FIELDS]),
                    'starts_on' => $rate->starts_on->toDateString(),
                    'pay_type' => $rate->payType->name,
                ]),
            ],
            'today' => today()->toDateString(),
        ]);
    }

    public function update(Request $request, Staff $staff): RedirectResponse
    {
        $details = $this->validateDetails($request, $staff);

        DB::transaction(function () use ($staff, $details) {
            $staff->update($details['staff']);
            $staff->locations()->sync($details['location_ids']);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Details saved.']);

        return to_route('staff.edit', $staff);
    }

    public function changePay(Request $request, Staff $staff): RedirectResponse
    {
        $startsOn = $request->validate(['starts_on' => ['required', 'date_format:Y-m-d']])['starts_on'];
        $pay = $this->validatePay($request, $staff);

        $this->staffService->changePay($staff, $pay, CarbonImmutable::parse($startsOn));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pay change saved.']);

        return to_route('staff.edit', $staff);
    }

    public function invite(Staff $staff): RedirectResponse
    {
        Inertia::flash('inviteLink', $this->loginService->invite($staff));

        return to_route('staff.edit', $staff);
    }

    public function createPin(Staff $staff): RedirectResponse
    {
        Inertia::flash('kioskPin', $this->loginService->createPin($staff));

        return to_route('staff.edit', $staff);
    }

    public function removePin(Staff $staff): RedirectResponse
    {
        $this->loginService->removePin($staff);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'PIN removed.']);

        return to_route('staff.edit', $staff);
    }

    public function updateKioskMode(Request $request, Staff $staff): RedirectResponse
    {
        $isAllowed = $request->validate(['can_use_kiosk_mode' => ['required', 'boolean']])['can_use_kiosk_mode'];
        $this->loginService->setKioskMode($staff, (bool) $isAllowed);
        Inertia::flash('toast', ['type' => 'success', 'message' => $isAllowed ? 'Kiosk mode allowed.' : 'Kiosk mode not allowed. Any tablet they left in it is signed out.']);

        return to_route('staff.edit', $staff);
    }

    public function updateStatus(Request $request, Staff $staff): RedirectResponse
    {
        $isActive = $request->validate(['is_active' => ['required', 'boolean']])['is_active'];

        if (! $isActive && AttendanceRecord::query()->where('staff_id', $staff->id)->where('is_open', true)->exists()) {
            throw ValidationException::withMessages(['is_active' => "{$staff->name} is clocked in. Their record must be closed first."]);
        }

        DB::transaction(function () use ($staff, $isActive) {
            if (! $isActive) {
                $this->rotaService->removeFutureShifts($staff);
                $this->loginService->endAccess($staff);
                $this->loginService->removePin($staff);
            }

            $staff->update(['is_active' => $isActive, 'left_on' => $isActive ? null : today()]);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => $staff->is_active ? 'Staff member activated.' : 'Staff member deactivated.']);

        return to_route('staff.edit', $staff);
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(?Staff $staff = null): array
    {
        $assignedLocations = $staff?->locations->pluck('id') ?? [];
        $currentPayType = $staff?->payRateOn(today())?->pay_type_id;

        return [
            'locations' => Location::query()->where('is_active', true)->orWhereIn('id', $assignedLocations)->orderBy('name')->get(['id', 'name']),
            'payTypes' => PayType::query()->where('is_active', true)->orWhere('id', $currentPayType)->orderBy('name')->get()
                ->map(fn (PayType $payType) => [...$payType->only(['id', 'name']), 'amounts' => $payType->kind->amounts()]),
        ];
    }

    /**
     * @return array{staff: array<string, mixed>, location_ids: list<int>}
     */
    private function validateDetails(Request $request, ?Staff $staff = null): array
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower($request->input('email'))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique(Staff::class)->ignore($staff)],
            'phone' => ['nullable', 'string', 'max:30'],
            'job_role' => ['nullable', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'location_ids' => ['required', 'array'],
            'location_ids.*' => ['integer', 'distinct', Rule::exists(Location::class, 'id')],
        ], [
            'email.unique' => 'This email is already used by another staff member.',
            'location_ids.required' => 'Choose at least one location.',
        ]);

        $locationIds = array_map(intval(...), array_values($validated['location_ids']));
        $newIds = array_diff($locationIds, $staff?->locations->pluck('id')->all() ?? []);

        if (Location::query()->whereIn('id', $newIds)->where('is_active', false)->exists()) {
            throw ValidationException::withMessages(['location_ids' => 'An inactive location cannot be assigned.']);
        }

        $removedShift = $staff
            ? $this->rotaService->futureShifts($staff)->first(fn (Shift $shift) => ! in_array($shift->location_id, $locationIds, true))
            : null;

        if ($removedShift) {
            throw ValidationException::withMessages(['location_ids' => "There are future shifts at {$removedShift->location->name}. Move or remove them first."]);
        }

        unset($validated['location_ids']);

        return ['staff' => $validated, 'location_ids' => $locationIds];
    }

    /**
     * Turn the amounts typed in pounds and hours into pence and minutes,
     * keeping only the ones this kind of pay needs.
     *
     * @return array<string, int|null>
     */
    private function validatePay(Request $request, ?Staff $staff = null): array
    {
        $payTypeId = $request->validate(['pay_type_id' => ['required', 'integer', Rule::exists(PayType::class, 'id')]])['pay_type_id'];
        $payType = PayType::query()->whereKey($payTypeId)->firstOrFail();

        if (! $payType->is_active && ! $staff?->payRates->contains('pay_type_id', $payType->id)) {
            throw ValidationException::withMessages(['pay_type_id' => 'This pay type is not active.']);
        }

        $needed = $payType->kind->amounts();
        $rules = fn (string $amount, int $max) => in_array($amount, $needed)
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
            'pay_type_id' => $payType->id,
            'hourly_rate_pence' => $convert('hourly_rate', 100),
            'yearly_salary_pence' => $convert('yearly_salary', 100),
            'contracted_weekly_minutes' => $convert('contracted_hours', 60),
            'overtime_rate_pence' => $convert('overtime_rate', 100),
        ];
    }
}
