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
     * One location's week or day of everyone, or month of one person.
     */
    public function index(Request $request, Location $location): Response
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['week', 'day', 'person'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'staff' => ['nullable', 'integer'],
        ]);
        $view = $filters['view'] ?? 'week';
        $date = CarbonImmutable::parse($filters['date'] ?? today());
        $monday = $date->startOfWeek(CarbonImmutable::MONDAY);
        $person = $view === 'person' ? $this->findPerson($location, $filters['staff'] ?? null) : null;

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

        $shifts = $location->shifts()
            // The day before too, for a night shift that is still running on the day shown.
            ->whereDate('day', '>=', $view === 'day' ? $from->subDay() : $from)
            ->whereDate('day', '<=', $to)
            ->when($view === 'day', fn (Builder $query) => $query->where('ends_at', '>', $from->startOfDay()->utc()))
            ->when($view === 'person', fn (Builder $query) => $query->where('staff_id', $person?->id))
            ->with(['staff.payHistory.payType.paidBreakRules', 'attendanceRecord'])
            ->orderBy('starts_at')
            ->get();
        $staff = $this->staffToShow($location, $shifts->pluck('staff_id')->push($person?->id)->all());
        $offDays = OffDay::query()->where('location_id', $location->id)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->get()->groupBy('staff_id');

        return Inertia::render('rota/index', [
            'view' => $view,
            'period' => [
                'date' => $date->toDateString(),
                'week_starts_on' => $monday->toDateString(),
                'previous' => $previous->toDateString(),
                'next' => $next->toDateString(),
            ],
            'weeks' => $this->describeWeeks($location, $view === 'day' ? $monday : $from, $to, $person, $shifts),
            'today' => today()->toDateString(),
            'staffId' => $person?->id,
            'publishing' => [
                'is_published' => RotaWeek::query()->where('location_id', $location->id)->whereDate('starts_on', $monday)->exists(),
                'draft_count' => $location->shifts()->inWeek($monday)->whereNull('published_at')->count(),
            ],
            'staff' => $staff->map(fn (Staff $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'can_work_here' => $person->is_active && $person->locations->contains($location),
                'contracted_minutes' => $person->payRateOn($monday, $location->id)?->contracted_weekly_minutes,
                'planned_minutes' => $shifts->where('staff_id', $person->id)->where('day', '>=', $from)->sum($this->rotaService->plannedMinutes(...)),
                'off_days' => $offDays->get($person->id)?->map(fn (OffDay $offDay) => $offDay->day->toDateString())->values() ?? [],
            ]),
            'shifts' => $shifts->map(fn (Shift $shift) => [
                ...$shift->only(['id', 'staff_id', 'planned_break_minutes', 'note']),
                'day' => $shift->day->toDateString(),
                'start' => $shift->starts_at->format('H:i'),
                'end' => $shift->ends_at->format('H:i'),
                'is_overnight' => $shift->isOvernight(),
                'has_clocked_in' => $shift->attendanceRecord !== null,
                'is_draft' => $shift->published_at === null,
            ]),
        ]);
    }

    public function store(Request $request, Location $location): RedirectResponse
    {
        $this->rotaService->saveShift($this->validateShift($request, $location), $request->boolean('allow_overlap'));

        return $this->backToRota('Shift added.');
    }

    public function update(Request $request, Location $location, Shift $shift): RedirectResponse
    {
        $this->rotaService->saveShift($this->validateShift($request, $location), $request->boolean('allow_overlap'), $shift);

        return $this->backToRota('Shift saved.');
    }

    public function destroy(Location $location, Shift $shift): RedirectResponse
    {
        $this->rotaService->removeShift($shift);

        return $this->backToRota('Shift removed.');
    }

    public function updateOff(Request $request, Location $location): RedirectResponse
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'integer'],
            'day' => ['required', 'date_format:Y-m-d'],
            'is_off' => ['required', 'boolean'],
        ]);
        $staff = Staff::query()->knownAt($location)->whereKey($validated['staff_id'])->firstOrFail();

        $this->rotaService->setOff($staff, $location, CarbonImmutable::parse($validated['day']), $request->boolean('is_off'));

        return $this->backToRota($request->boolean('is_off') ? 'Marked Off.' : 'No longer marked Off.');
    }

    public function copyLastWeek(Request $request, Location $location): RedirectResponse
    {
        Inertia::flash('copyResult', $this->rotaService->copyLastWeek($this->validateWeek($request), $location));

        return back();
    }

    public function publish(Request $request, Location $location): RedirectResponse
    {
        $this->rotaService->publish($location, $this->validateWeek($request));

        return $this->backToRota('Rota published.');
    }

    private function validateWeek(Request $request): CarbonImmutable
    {
        return CarbonImmutable::parse($request->validate(['week' => ['required', 'date_format:Y-m-d']])['week'])->startOfWeek(CarbonImmutable::MONDAY);
    }

    /**
     * The person chosen, or the first active one.
     */
    private function findPerson(Location $location, int|string|null $staffId): ?Staff
    {
        return Staff::query()
            ->knownAt($location)
            ->when($staffId, fn (Builder $query) => $query->whereKey($staffId), fn (Builder $query) => $query->where('is_active', true)->orderBy('name'))
            ->with('payHistory.payType.payRates')
            ->first();
    }

    /**
     * Active staff at the location, and anyone else who must be shown.
     *
     * @param  array<int, int|null>  $includedIds
     * @return Collection<int, Staff>
     */
    private function staffToShow(Location $location, array $includedIds): Collection
    {
        return Staff::query()
            ->with(['locations', 'payHistory.payType.payRates'])
            ->where(fn (Builder $query) => $query
                ->whereIn('id', array_filter($includedIds))
                ->orWhere(fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->whereRelation('locations', 'locations.id', $location->id)))
            ->orderBy('name')
            ->get();
    }

    /**
     * The weeks shown. Hours are for one person, so they are empty when everyone is shown.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return list<array{starts_on: string, days: list<string>, planned_minutes: int|null, contracted_minutes: int|null}>
     */
    private function describeWeeks(Location $location, CarbonImmutable $from, CarbonImmutable $to, ?Staff $person, Collection $shifts): array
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
                'contracted_minutes' => $person?->payRateOn($monday, $location->id)?->contracted_weekly_minutes,
            ];
        }

        return $weeks;
    }

    /**
     * @return array{staff_id: int, location_id: int, day: string, start: string, end: string, planned_break_minutes: int, note: string|null}
     */
    private function validateShift(Request $request, Location $location): array
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'integer', Rule::in(Staff::query()->knownAt($location)->pluck('id'))],
            'day' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
            'planned_break_minutes' => ['required', 'integer', 'between:0,480'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['staff_id.in' => 'This person is not assigned to this location.'], ['staff_id' => 'person']);

        return [
            'staff_id' => (int) $validated['staff_id'],
            'location_id' => $location->id,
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
