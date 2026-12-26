<?php

namespace App\Modules\Rota;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\OffDay;
use App\Models\RotaWeek;
use App\Models\Shift;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RotaController extends Controller
{
    public function __construct(private RotaService $rotaService) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'week' => ['nullable', 'date_format:Y-m-d'],
            'location' => ['nullable', 'integer'],
        ]);
        $monday = CarbonImmutable::parse($filters['week'] ?? today())->startOfWeek(CarbonImmutable::MONDAY);
        $locationId = isset($filters['location']) ? (int) $filters['location'] : null;

        $shifts = Shift::query()->inWeek($monday)->with(['staff.payRates.payType.paidBreakRules', 'attendanceRecord'])->orderBy('starts_at')->get();
        $shiftsShown = $locationId ? $shifts->where('location_id', $locationId) : $shifts;

        $staff = Staff::query()
            ->with(['locations', 'payRates'])
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $shiftsShown->pluck('staff_id'))
                ->orWhere(fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->when($locationId, fn (Builder $query) => $query->whereRelation('locations', 'locations.id', $locationId))))
            ->orderBy('name')
            ->get();
        $offDays = OffDay::query()
            ->whereDate('day', '>=', $monday)
            ->whereDate('day', '<=', $monday->addDays(6))
            ->get()
            ->groupBy('staff_id');

        $publishedLocationIds = RotaWeek::query()->whereDate('starts_on', $monday)->pluck('location_id');

        return Inertia::render('rota/index', [
            'week' => [
                'starts_on' => $monday->toDateString(),
                'days' => array_map(fn (int $offset) => $monday->addDays($offset)->toDateString(), range(0, 6)),
                'previous' => $monday->subWeek()->toDateString(),
                'next' => $monday->addWeek()->toDateString(),
            ],
            'today' => today()->toDateString(),
            'locationId' => $locationId,
            'locations' => Location::query()
                ->where('is_active', true)
                ->orWhereIn('id', $shifts->pluck('location_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'is_active'])
                ->map(fn (Location $location) => [
                    ...$location->only(['id', 'name', 'is_active']),
                    'is_published' => $publishedLocationIds->contains($location->id),
                    'draft_count' => $shifts->where('location_id', $location->id)->whereNull('published_at')->count(),
                ]),
            'staff' => $staff->map(fn (Staff $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'is_active' => $person->is_active,
                'location_ids' => $person->locations->where('is_active', true)->pluck('id')->values(),
                'contracted_minutes' => $person->payRateOn($monday)?->contracted_weekly_minutes,
                // Across every location, even when one is chosen.
                'planned_minutes' => $shifts->where('staff_id', $person->id)->sum($this->rotaService->plannedMinutes(...)),
                'off_days' => $offDays->get($person->id)?->map(fn (OffDay $offDay) => $offDay->day->toDateString())->values() ?? [],
            ]),
            'shifts' => $shiftsShown->values()->map(fn (Shift $shift) => [
                ...$shift->only(['id', 'staff_id', 'location_id', 'planned_break_minutes', 'note']),
                'day' => $shift->day->toDateString(),
                'start' => $shift->starts_at->format('H:i'),
                'end' => $shift->ends_at->format('H:i'),
                'is_overnight' => $shift->isOvernight(),
                'has_clocked_in' => $shift->attendanceRecord !== null,
                'is_draft' => $shift->published_at === null,
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->rotaService->saveShift($this->validateShift($request), $request->boolean('allow_overlap'));

        return $this->backToRota('Shift added.');
    }

    public function update(Request $request, Shift $shift): RedirectResponse
    {
        $this->rotaService->saveShift($this->validateShift($request), $request->boolean('allow_overlap'), $shift);

        return $this->backToRota('Shift saved.');
    }

    public function destroy(Shift $shift): RedirectResponse
    {
        $this->rotaService->removeShift($shift);

        return $this->backToRota('Shift removed.');
    }

    public function updateOff(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists(Staff::class, 'id')],
            'day' => ['required', 'date_format:Y-m-d'],
            'is_off' => ['required', 'boolean'],
        ]);
        $staff = Staff::query()->whereKey($validated['staff_id'])->firstOrFail();

        $this->rotaService->setOff($staff, CarbonImmutable::parse($validated['day']), $request->boolean('is_off'));

        return $this->backToRota($request->boolean('is_off') ? 'Marked Off.' : 'No longer marked Off.');
    }

    public function copyLastWeek(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'week' => ['required', 'date_format:Y-m-d'],
            'location_id' => ['nullable', 'integer', Rule::exists(Location::class, 'id')],
        ]);
        $monday = CarbonImmutable::parse($validated['week'])->startOfWeek(CarbonImmutable::MONDAY);

        Inertia::flash('copyResult', $this->rotaService->copyLastWeek($monday, $validated['location_id'] ?? null));

        return back();
    }

    public function publish(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'week' => ['required', 'date_format:Y-m-d'],
            'location_id' => ['required', 'integer', Rule::exists(Location::class, 'id')],
        ]);
        $location = Location::query()->whereKey($validated['location_id'])->firstOrFail();

        $this->rotaService->publish($location, CarbonImmutable::parse($validated['week'])->startOfWeek(CarbonImmutable::MONDAY));

        return $this->backToRota("{$location->name} published.");
    }

    /**
     * @return array{staff_id: int, location_id: int, day: string, start: string, end: string, planned_break_minutes: int, note: string|null}
     */
    private function validateShift(Request $request): array
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists(Staff::class, 'id')],
            'location_id' => ['required', 'integer', Rule::exists(Location::class, 'id')],
            'day' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
            'planned_break_minutes' => ['required', 'integer', 'between:0,480'],
            'note' => ['nullable', 'string', 'max:500'],
        ], attributes: ['staff_id' => 'person', 'location_id' => 'location']);

        return [
            'staff_id' => (int) $validated['staff_id'],
            'location_id' => (int) $validated['location_id'],
            'day' => $validated['day'],
            'start' => $validated['start'],
            'end' => $validated['end'],
            'planned_break_minutes' => (int) $validated['planned_break_minutes'],
            'note' => $validated['note'] ?? null,
        ];
    }

    private function backToRota(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
