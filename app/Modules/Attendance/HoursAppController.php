<?php

namespace App\Modules\Attendance;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The staff app's My hours screen. Hours only, never pay.
 */
class HoursAppController extends Controller
{
    public function index(Request $request, #[CurrentUser('staff')] Staff $staff, AttendanceService $attendanceService): JsonResponse
    {
        $week = $request->validate(['week' => ['nullable', 'date_format:Y-m-d']])['week'] ?? null;
        $monday = CarbonImmutable::parse($week ?? today())->startOfWeek(CarbonImmutable::MONDAY);

        return response()->json([
            'week' => [
                'starts_on' => $monday->toDateString(),
                'ends_on' => $monday->addDays(6)->toDateString(),
                'previous' => $monday->subWeek()->toDateString(),
                'next' => $monday->addWeek()->isFuture() ? null : $monday->addWeek()->toDateString(),
            ],
            ...$attendanceService->hours($staff, $monday),
        ]);
    }
}
