<?php

namespace App\Modules\Attendance;

use App\Enums\KioskAction;
use App\Http\Controllers\Controller;
use App\Models\AttendancePhoto;
use App\Models\Kiosk;
use App\Models\Location;
use App\Models\Staff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The shared tablet's page, and setting it up. Nobody is signed in on a kiosk: every request sends the PIN.
 */
class KioskController extends Controller
{
    private const COOKIE = 'kiosk';

    public function __construct(private KioskService $kioskService, private ClockService $clockService) {}

    /**
     * Turn the device the owner is using into a kiosk, and sign them out of it.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        $token = $this->kioskService->setUp($location);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('kiosk.show')->withCookie(Cookie::forever(self::COOKIE, $token));
    }

    public function destroy(Kiosk $kiosk): RedirectResponse
    {
        $kiosk->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Kiosk removed.']);

        return to_route('locations.index');
    }

    public function show(Request $request): Response
    {
        $token = $request->cookie(self::COOKIE);
        $kiosk = $this->kioskService->find($token);

        if ($kiosk && is_string($token)) {
            // Browsers drop old cookies, so start its time again.
            Cookie::queue(Cookie::forever(self::COOKIE, $token));
        }

        return Inertia::render('kiosk', ['location' => $kiosk?->location->name]);
    }

    /**
     * Who the PIN belongs to and what they can do now.
     */
    public function checkPin(Request $request): JsonResponse
    {
        [, $staff] = $this->identify($request);

        return $this->describe($staff);
    }

    public function clock(Request $request): JsonResponse
    {
        [$kiosk, $staff] = $this->identify($request);
        $validated = $request->validate([
            'action' => ['required', Rule::enum(KioskAction::class)],
            'without_shift' => ['boolean'],
            'photo' => ['required', 'file', 'mimetypes:image/jpeg', 'max:2048'],
        ], ['photo.*' => 'The photo didn’t work. Try again.']);

        $this->kioskService->clock($kiosk, $staff, KioskAction::from($validated['action']), $validated['photo'], $request->boolean('without_shift'));

        return $this->describe($staff);
    }

    public function photo(AttendancePhoto $photo): StreamedResponse
    {
        abort_unless(Storage::disk(AttendancePhoto::DISK)->exists($photo->path), 404);

        // Not kept by the browser, so deleting it here really deletes it.
        return Storage::disk(AttendancePhoto::DISK)->response($photo->path, headers: ['Cache-Control' => 'no-store, private']);
    }

    /**
     * @return array{Kiosk, Staff}
     */
    private function identify(Request $request): array
    {
        $kiosk = $this->kioskService->find($request->cookie(self::COOKIE)) ?? abort(403, 'This device is not a kiosk.');
        $pin = $request->validate(['pin' => ['required', 'string', 'max:10']])['pin'];

        return [$kiosk, $this->kioskService->findStaff($kiosk, $pin)];
    }

    private function describe(Staff $staff): JsonResponse
    {
        return response()->json(['name' => $staff->name, ...$this->clockService->home($staff)]);
    }
}
