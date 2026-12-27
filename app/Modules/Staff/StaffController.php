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
                ->with(['locations:id,name', 'payHistory.payType'])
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
                    'pay_types' => $staff->locations->map(fn (Location $location) => $staff->payTypeOn(today(), $location->id)?->name)->filter()->unique()->values(),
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
        $payTypes = $this->validatePayTypes($request, $details['location_ids']);
        $pin = $this->validatePin($request);

        $staff = DB::transaction(function () use ($details, $payTypes, $pin) {
            $staff = $this->staffService->add($details['staff'], $payTypes);

            if ($pin !== null) {
                $this->loginService->createPin($staff, $pin);
            }

            return $staff;
        });

        if ($pin !== null) {
            Inertia::flash('kioskPin', $pin);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Staff member added.']);

        return to_route('staff.edit', $staff);
    }

    public function edit(Staff $staff): Response
    {
        $staff->load(['locations', 'payHistory.payType.payRates']);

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
                'future_shifts' => $this->rotaService->futureShifts($staff)->map(fn (Shift $shift) => [
                    'id' => $shift->id,
                    'day' => $shift->day->toDateString(),
                    'start' => $shift->starts_at->format('H:i'),
                    'end' => $shift->ends_at->format('H:i'),
                    'location' => $shift->location->name,
                ]),
                'pay' => $this->describePay($staff),
            ],
            'today' => today()->toDateString(),
        ]);
    }

    public function update(Request $request, Staff $staff): RedirectResponse
    {
        $details = $this->validateDetails($request, $staff);

        $this->staffService->update($staff, $details['staff'], $details['location_ids']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Details saved.']);

        return to_route('staff.edit', $staff);
    }

    public function changePay(Request $request, Staff $staff): RedirectResponse
    {
        $startsOn = $request->validate([
            'pay_type_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
        ], attributes: ['pay_type_id' => 'pay type'])['starts_on'];

        $this->staffService->changePayType($staff, $this->validatePayType($request->input('pay_type_id'), $staff), CarbonImmutable::parse($startsOn));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pay change saved.']);

        return to_route('staff.edit', $staff);
    }

    public function invite(Staff $staff): RedirectResponse
    {
        Inertia::flash('inviteLink', $this->loginService->invite($staff));

        return to_route('staff.edit', $staff);
    }

    public function createPin(Request $request, Staff $staff): RedirectResponse
    {
        Inertia::flash('kioskPin', $this->loginService->createPin($staff, $this->validatePin($request)));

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
        $locationIds = $staff?->locations->pluck('id') ?? [];
        $payTypeIds = $staff?->payHistory->pluck('pay_type_id')->filter() ?? [];

        return [
            'locations' => Location::query()
                ->where('is_active', true)
                ->orWhereIn('id', $locationIds)
                ->with(['payTypes' => fn ($query) => $query
                    ->where(fn (Builder $query) => $query->where('is_active', true)->orWhereIn('id', $payTypeIds))
                    ->with('payRates')
                    ->orderBy('name')])
                ->orderBy('name')
                ->get()
                ->map(fn (Location $location) => [
                    ...$location->only(['id', 'name', 'currency']),
                    'pay_types' => $location->payTypes->map(fn (PayType $payType) => [
                        ...$payType->only(['id', 'name']),
                        'rate' => $payType->rateOn(today())?->only(PayRate::AMOUNTS),
                    ]),
                ]),
        ];
    }

    /**
     * Pay at each location they work at, and any they used to, by location name.
     *
     * @return list<array{location_id: int, location: string, currency: string, works_here: bool, pay_type_id: int|null, history: list<array{id: int, pay_type: string|null, starts_on: string, is_current: bool, rate: array<string, int|null>|null}>}>
     */
    private function describePay(Staff $staff): array
    {
        $locations = Location::query()
            ->whereKey([...$staff->locations->pluck('id'), ...$staff->payHistory->pluck('location_id')])
            ->orderBy('name')
            ->get()
            ->toBase();

        return array_values($locations->map(fn (Location $location) => [
            'location_id' => $location->id,
            'location' => $location->name,
            'currency' => $location->currency->value,
            'works_here' => $staff->locations->contains($location),
            'pay_type_id' => $staff->payTypeOn(today(), $location->id)?->id,
            'history' => $this->describePayHistory($staff, $location),
        ])->all());
    }

    /**
     * Newest first, each with the latest amounts it had, or will start with.
     *
     * @return list<array{id: int, pay_type: string|null, starts_on: string, is_current: bool, rate: array<string, int|null>|null}>
     */
    private function describePayHistory(Staff $staff, Location $location): array
    {
        $lines = [];
        $lastDay = null;

        foreach ($staff->payHistory->where('location_id', $location->id)->reverse() as $line) {
            $shownOn = collect([today()->toImmutable(), $lastDay])->filter()->min()->max($line->starts_on);
            $lines[] = [
                'id' => $line->id,
                // Empty from the day they stopped working there.
                'pay_type' => $line->payType?->name,
                'starts_on' => $line->starts_on->toDateString(),
                'is_current' => $line->starts_on->lte(today()) && ($lastDay === null || $lastDay->gte(today())),
                'rate' => $line->payType?->rateOn($shownOn)?->only(PayRate::AMOUNTS),
            ];
            $lastDay = $line->starts_on->subDay();
        }

        return $lines;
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
     * The one shown on the form, either random or typed by the owner.
     */
    private function validatePin(Request $request): ?string
    {
        return $request->validate(
            ['pin' => ['nullable', 'string', 'digits:'.StaffLoginService::PIN_LENGTH]],
            ['pin.digits' => 'The PIN must be '.StaffLoginService::PIN_LENGTH.' digits.'],
        )['pin'] ?? null;
    }

    /**
     * One for each location, because each has its own.
     *
     * @param  list<int>  $locationIds
     * @return list<PayType>
     */
    private function validatePayTypes(Request $request, array $locationIds): array
    {
        $rules = array_fill_keys(array_map(fn (int $id) => "pay_type_ids.{$id}", $locationIds), ['required', 'integer']);
        $chosen = $request->validate($rules, ['pay_type_ids.*.required' => 'Choose a pay type for this location.'])['pay_type_ids'];
        $payTypes = [];

        foreach ($locationIds as $id) {
            $payTypes[] = $payType = $this->validatePayType($chosen[$id], field: "pay_type_ids.{$id}");

            if ($payType->location_id !== $id) {
                throw ValidationException::withMessages(["pay_type_ids.{$id}" => 'This pay type is for another location.']);
            }
        }

        return $payTypes;
    }

    private function validatePayType(mixed $id, ?Staff $staff = null, string $field = 'pay_type_id'): PayType
    {
        $payType = PayType::query()->whereKey($id)->first() ?? throw ValidationException::withMessages([$field => 'This pay type doesn’t exist any more.']);
        $problem = match (true) {
            $staff && ! $staff->locations->contains('id', $payType->location_id) => 'This person doesn’t work at that location.',
            ! $payType->is_active && ! $staff?->payHistory->contains('pay_type_id', $payType->id) => 'This pay type is not active.',
            $payType->payRates->isEmpty() => 'This pay type has no amounts yet. Add them in Pay types first.',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages([$field => $problem]);
        }

        return $payType;
    }
}
