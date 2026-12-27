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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RotaController extends Controller
{
    public function __construct(private RotaService $rotaService) {}

    /**
     * A week of everyone, a day of everyone, or a month of one person.
     */
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['week', 'day', 'person'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'location' => ['nullable', 'integer'],
            'staff' => ['nullable', 'integer'],
        ]);
        $view = $filters['view'] ?? 'week';
        $date = CarbonImmutable::parse($filters['date'] ?? today());
        $monday = $date->startOfWeek(CarbonImmutable::MONDAY);
        $locationId = isset($filters['location']) ? (int) $filters['location'] : null;
        $person = $view === 'person' ? $this->findPerson($filters['staff'] ?? null) : null;

        [$from, $to, $previous, $next] = match ($view) {
            'day' => [$date, $date, $date->subDay(), $date->addDay()],
            // Whole weeks, so each one's hours can be compared with the contracted hours.
            'person' => [
                $date->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY),
                $date->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay(),
                $date->startOfMonth()->subMonth(),
                $date->startOfMonth()->addMonth(),
            ],
            default => [$monday, $monday->addDays(6), $monday->subWeek(), $monday->addWeek()],
        };

        $shifts = Shift::query()
            // The day before too, for a night shift that is still running on the day shown.
            ->whereDate('day', '>=', $view === 'day' ? $from->subDay() : $from)
            ->whereDate('day', '<=', $to)
            ->when($view === 'day', fn (Builder $query) => $query->where('ends_at', '>', $from->startOfDay()->utc()))
            ->when($view === 'person', fn (Builder $query) => $query->where('staff_id', $person?->id))
            ->with(['staff.payHistory.payType.paidBreakRules', 'attendanceRecord'])
            ->orderBy('starts_at')
            ->get();
        // One person's month shows everywhere they work.
        $shiftsShown = $locationId && ! $person ? $shifts->where('location_id', $locationId) : $shifts;
        $staff = $this->staffToShow($shiftsShown->pluck('staff_id')->push($person?->id)->all(), $person ? null : $locationId);
        $offDays = OffDay::query()->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->get()->groupBy('staff_id');

        return Inertia::render('rota/index', [
            'view' => $view,
            'period' => [
                'date' => $date->toDateString(),
                'week_starts_on' => $monday->toDateString(),
                'previous' => $previous->toDateString(),
                'next' => $next->toDateString(),
            ],
            'weeks' => $this->describeWeeks($view === 'day' ? $monday : $from, $to, $person, $shifts),
            'today' => today()->toDateString(),
            'locationId' => $locationId,
            'staffId' => $person?->id,
            'locations' => $this->describeLocations($monday, $shifts->pluck('location_id')->all()),
            'staff' => $staff->map(fn (Staff $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'is_active' => $person->is_active,
                'location_ids' => $person->locations->where('is_active', true)->pluck('id')->values(),
                'contracted_minutes' => $person->payRateOn($monday)?->contracted_weekly_minutes,
                // Across every location, even when one is chosen.
                'planned_minutes' => $shifts->where('staff_id', $person->id)->where('day', '>=', $from)->sum($this->rotaService->plannedMinutes(...)),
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
     * The person chosen, or the first active one.
     */
    private function findPerson(int|string|null $staffId): ?Staff
    {
        return Staff::query()
            ->when($staffId, fn (Builder $query) => $query->whereKey($staffId), fn (Builder $query) => $query->where('is_active', true)->orderBy('name'))
            ->with('payHistory.payType.payRates')
            ->first();
    }

    /**
     * Active staff, at one location if it is chosen, and anyone else who must be shown.
     *
     * @param  array<int, int|null>  $includedIds
     * @return Collection<int, Staff>
     */
    private function staffToShow(array $includedIds, ?int $locationId): Collection
    {
        return Staff::query()
            ->with(['locations', 'payHistory.payType.payRates'])
            ->where(fn (Builder $query) => $query
                ->whereIn('id', array_filter($includedIds))
                ->orWhere(fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->when($locationId, fn (Builder $query) => $query->whereRelation('locations', 'locations.id', $locationId))))
            ->orderBy('name')
            ->get();
    }

    /**
     * The weeks shown. Hours are for one person, so they are empty when everyone is shown.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return list<array{starts_on: string, days: list<string>, planned_minutes: int|null, contracted_minutes: int|null}>
     */
    private function describeWeeks(CarbonImmutable $from, CarbonImmutable $to, ?Staff $person, Collection $shifts): array
    {
        $weeks = [];

        for ($monday = $from; $monday->lte($to); $monday = $monday->addWeek()) {
            $days = array_map(fn (int $offset) => $monday->addDays($offset)->toDateString(), range(0, 6));
            $weeks[] = [
                'starts_on' => $monday->toDateString(),
                'days' => $days,
                'planned_minutes' => $person
                    ? $shifts->filter(fn (Shift $shift) => in_array($shift->day->toDateString(), $days, true))->sum($this->rotaService->plannedMinutes(...))
                    : null,
                'contracted_minutes' => $person?->payRateOn($monday)?->contracted_weekly_minutes,
            ];
        }

        return $weeks;
    }

    /**
     * Whether each location's week is published, and how many drafts it has.
     *
     * @param  array<int, int>  $includedIds  shown even if inactive, because shifts are there
     * @return \Illuminate\Support\Collection<int, covariant array<string, mixed>>
     */
    private function describeLocations(CarbonImmutable $monday, array $includedIds): \Illuminate\Support\Collection
    {
        $publishedIds = RotaWeek::query()->whereDate('starts_on', $monday)->pluck('location_id');
        $draftLocationIds = Shift::query()->inWeek($monday)->whereNull('published_at')->pluck('location_id');

        return Location::query()
            ->where('is_active', true)
            ->orWhereIn('id', $includedIds)
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->toBase()
            ->map(fn (Location $location) => [
                ...$location->only(['id', 'name', 'is_active']),
                'is_published' => $publishedIds->contains($location->id),
                'draft_count' => $draftLocationIds->filter(fn (int $id) => $id === $location->id)->count(),
            ]);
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
