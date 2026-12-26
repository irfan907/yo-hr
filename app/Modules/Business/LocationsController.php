<?php

namespace App\Modules\Business;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Shift;
use App\Modules\Rota\RotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LocationsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('business/locations', [
            'locations' => Location::query()
                ->with('kiosks:id,location_id,created_at')
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->get(['id', 'name', 'address', 'latitude', 'longitude', 'clock_in_distance_metres', 'is_active'])
                ->map(fn (Location $location) => [
                    ...$location->attributesToArray(),
                    'kiosks' => $location->kiosks->map(fn (Kiosk $kiosk) => ['id' => $kiosk->id, 'set_up_on' => $kiosk->created_at->toDateString()]),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Location::query()->create($this->validateLocation($request));

        return $this->backToList('Location added.');
    }

    public function update(Request $request, Location $location): RedirectResponse
    {
        $location->update($this->validateLocation($request));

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

        $location->update($validated);

        return $this->backToList($location->is_active ? 'Location activated.' : 'Location deactivated.');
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
