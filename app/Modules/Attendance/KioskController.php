<?php

namespace App\Modules\Attendance;

use App\Enums\KioskAction;
use App\Http\Controllers\Controller;
use App\Models\AttendancePhoto;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Staff;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kiosk mode in the staff app. The tablet stays signed in as the person who turned it on ($account),
 * and every request also sends the PIN of whoever is standing at it.
 */
class KioskController extends Controller
{
    public function __construct(private KioskService $kioskService, private ClockService $clockService) {}

    /**
     * Whether this person can turn kiosk mode on, and where.
     */
    public function show(#[CurrentUser('staff')] Staff $account): JsonResponse
    {
        $locations = $account->can_use_kiosk_mode ? $this->kioskService->locations($account) : collect();

        return response()->json([
            'can_use' => $account->can_use_kiosk_mode,
            // For older apps, which ask for the camera whichever location is chosen. Newer ones use the location's own.
            'needs_photo' => $locations->isEmpty() || $locations->contains(fn (Location $location) => $location->takes_kiosk_photos),
            'locations' => $locations->map(fn (Location $location) => [
                ...$location->only(['id', 'name']),
                'needs_photo' => $location->takes_kiosk_photos,
            ])->values(),
        ]);
    }

    public function turnOn(Request $request, #[CurrentUser('staff')] Staff $account): JsonResponse
    {
        $locationId = $request->validate(['location_id' => ['required', 'integer']], ['location_id.required' => 'Choose a location.'])['location_id'];
        $kiosk = $this->kioskService->turnOn($account, (int) $locationId);

        return response()->json(['location' => $kiosk->location->name]);
    }

    public function turnOff(Request $request, #[CurrentUser('staff')] Staff $account): JsonResponse
    {
        $this->kioskService->turnOff($account, $this->validatePin($request));

        return response()->json(status: 204);
    }

    /**
     * Who the PIN belongs to and what they can do now.
     */
    public function checkPin(Request $request, #[CurrentUser('staff')] Staff $account): JsonResponse
    {
        $kiosk = $this->kioskService->find($account);

        return $this->describe($kiosk, $this->kioskService->findStaff($account, $this->validatePin($request)));
    }

    public function clock(Request $request, #[CurrentUser('staff')] Staff $account): JsonResponse
    {
        $kiosk = $this->kioskService->find($account);
        $staff = $this->kioskService->findStaff($account, $this->validatePin($request));
        $needsPhoto = $kiosk->location->takes_kiosk_photos;
        $validated = $request->validate([
            'action' => ['required', Rule::enum(KioskAction::class)],
            'without_shift' => ['boolean'],
            // Older apps always send one. It isn't kept while photos are turned off.
            'photo' => $needsPhoto ? ['required', 'string', 'max:3000000'] : ['exclude'],
        ], ['photo.*' => 'The photo didn’t work. Try again.']);

        $photo = $needsPhoto ? $this->decodePhoto($validated['photo']) : null;

        $this->kioskService->clock($kiosk, $staff, KioskAction::from($validated['action']), $photo, $request->boolean('without_shift'));

        return $this->describe($kiosk, $staff);
    }

    /**
     * In the admin panel, for the record's own location.
     */
    public function photo(Location $location, AttendancePhoto $photo): StreamedResponse
    {
        abort_unless(Storage::disk(AttendancePhoto::DISK)->exists($photo->path), 404);

        // Not kept by the browser, so deleting it here really deletes it.
        return Storage::disk(AttendancePhoto::DISK)->response($photo->path, headers: ['Cache-Control' => 'no-store, private']);
    }

    private function validatePin(Request $request): string
    {
        return $request->validate(['pin' => ['required', 'string', 'max:10']])['pin'];
    }

    /**
     * The app sends the photo as base64 text.
     */
    private function decodePhoto(string $photo): string
    {
        $contents = base64_decode($photo, true) ?: '';
        $details = @getimagesizefromstring($contents);

        if (! $details || $details['mime'] !== 'image/jpeg') {
            throw ValidationException::withMessages(['photo' => 'The photo didn’t work. Try again.']);
        }

        return $contents;
    }

    private function describe(Kiosk $kiosk, Staff $staff): JsonResponse
    {
        return response()->json(['name' => $staff->name, 'needs_photo' => $kiosk->location->takes_kiosk_photos, ...$this->clockService->home($staff, $kiosk->location_id)]);
    }
}
