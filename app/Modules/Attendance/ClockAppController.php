<?php

namespace App\Modules\Attendance;

use App\Enums\ClockMethod;
use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Modules\Business\TestTools;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The staff app's Home screen. Every action answers with the new Home screen.
 */
class ClockAppController extends Controller
{
    public function __construct(private ClockService $clockService) {}

    public function show(#[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        return response()->json($this->clockService->home($staff));
    }

    public function clockIn(Request $request, #[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $request->validate(['without_shift' => ['boolean']]);
        $this->clockService->clockIn($staff, $this->validatePosition($request), $request->boolean('without_shift'), ClockMethod::App);

        return $this->show($staff);
    }

    public function clockOut(Request $request, #[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $this->clockService->clockOut($staff, $this->validatePosition($request), ClockMethod::App);

        return $this->show($staff);
    }

    public function startBreak(#[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $this->clockService->startBreak($staff);

        return $this->show($staff);
    }

    public function endBreak(#[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $this->clockService->endBreak($staff);

        return $this->show($staff);
    }

    /**
     * @return array{latitude: float, longitude: float, accuracy: float}
     */
    private function validatePosition(Request $request): array
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0'],
        ]);

        return TestTools::position([
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
            'accuracy' => (float) $validated['accuracy'],
        ]);
    }
}
