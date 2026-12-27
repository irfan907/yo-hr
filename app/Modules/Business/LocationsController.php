<?php

namespace App\Modules\Business;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\Staff;
use App\Modules\Rota\RotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LocationsController extends Controller
{
    private const HISTORY_LIMIT = 200;

    /** What the History page shows of a location. */
    private const LOGGED = ['name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'is_active'];

    public function index(): Response
    {
        $staff = Staff::query()->where('is_active', true)->with('locations')->orderBy('name')->get();

        return Inertia::render('business/locations', [
            'locations' => Location::query()
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->get(['id', 'name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'is_active'])
                ->toBase()
                ->map(fn (Location $location) => [
                    ...$location->toArray(),
                    // They would have nowhere to clock in without it.
                    'only_location_of' => $staff
                        ->filter(fn (Staff $person) => $person->locations->where('is_active', true)->pluck('id')->all() === [$location->id])
                        ->pluck('name')
                        ->values(),
                ]),
        ]);
    }

    /**
     * Who changed this location or its rota, newest first.
     */
    public function history(Location $location): Response
    {
        return Inertia::render('business/location-history', [
            'location' => $location->only(['id', 'name']),
            'limit' => self::HISTORY_LIMIT,
            'entries' => ChangeLog::query()
                ->where('location_id', $location->id)
                ->with('user')
                ->latest('id')
                ->limit(self::HISTORY_LIMIT)
                ->get()
                ->toBase()
                ->map(fn (ChangeLog $log) => [
                    'id' => $log->id,
                    'action' => Str::ucfirst($log->action),
                    'by' => $log->user?->name,
                    'at' => $log->created_at->format('D j M Y, g:ia'),
                    'details' => $this->describeValues($log),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->saveWithLog(new Location($this->validateLocation($request)), 'location added');

        return $this->backToList('Location added.');
    }

    public function update(Request $request, Location $location): RedirectResponse
    {
        $this->saveWithLog($location->fill($this->validateLocation($request)), 'location changed');

        return $this->backToList('Location saved.');
    }

    public function updateStatus(Request $request, Location $location, RotaService $rotaService): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $futureShifts = $rotaService->futureShifts(location: $location);

        if (! $validated['is_active'] && $futureShifts->isNotEmpty()) {
            throw ValidationException::withMessages(['is_active' => sprintf(
                'Move or remove these future shifts first: %s.',
                $futureShifts->map(fn (Shift $shift) => "{$shift->staff->name} on {$shift->day->format('D j M')}")->implode(', '),
            )]);
        }

        $clockedIn = AttendanceRecord::query()->where('location_id', $location->id)->where('is_open', true)->with('staff')->get();

        if (! $validated['is_active'] && $clockedIn->isNotEmpty()) {
            throw ValidationException::withMessages(['is_active' => "Someone is clocked in here: {$clockedIn->pluck('staff.name')->implode(', ')}."]);
        }

        $this->saveWithLog($location->fill($validated), $validated['is_active'] ? 'location activated' : 'location deactivated');

        return $this->backToList($location->is_active ? 'Location activated.' : 'Location deactivated.');
    }

    private function saveWithLog(Location $location, string $action): void
    {
        $changed = array_flip(array_keys($location->getDirty()));

        if ($location->exists && $changed === []) {
            return;
        }

        $old = $location->exists ? array_intersect_key($location->getOriginal(), $changed) : null;

        DB::transaction(function () use ($location, $action, $old) {
            $location->save();
            $new = $location->only($old === null ? self::LOGGED : array_keys($old));
            ChangeLog::record($location, $action, $old, $new, locationId: $location->id);
        });
    }

    /**
     * Each value, with the old one too when it changed.
     *
     * @return list<array{label: string, old: string|null, new: string, is_changed: bool}>
     */
    private function describeValues(ChangeLog $log): array
    {
        $old = $log->old_values ?? [];
        $new = $log->new_values ?? $old;
        $details = [];

        foreach ($new as $field => $value) {
            $isChanged = $log->new_values !== null && array_key_exists($field, $old) && $old[$field] !== $value;

            if ($isChanged || ($value !== null && ! is_bool($value))) {
                $details[] = [
                    'label' => Str::ucfirst(str_replace('_', ' ', $field)),
                    'old' => $isChanged ? $this->describeValue($old[$field]) : null,
                    'new' => $this->describeValue($value),
                    'is_changed' => $isChanged,
                ];
            }
        }

        return $details;
    }

    private function describeValue(mixed $value): string
    {
        return match ($value) {
            null => 'none',
            true => 'yes',
            false => 'no',
            default => (string) $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLocation(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'clock_in_distance_metres' => ['required', 'integer', 'between:10,5000'],
        ], attributes: [
            'clock_in_distance_metres' => 'clock-in distance',
        ]);
    }

    private function backToList(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('locations.index');
    }
}
