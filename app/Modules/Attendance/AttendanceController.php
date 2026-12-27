<?php

namespace App\Modules\Attendance;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function __construct(private AttendanceService $attendanceService) {}

    public function today(Location $location): Response
    {
        return Inertia::render('attendance/today', [
            'now' => now()->format('H:i'),
            'day' => today()->toDateString(),
            'groups' => $this->attendanceService->today($location),
            'requests' => $this->attendanceService->openRequests($location),
            'toCheck' => $this->attendanceService->toCheck($location),
        ]);
    }

    public function index(Request $request, Location $location): Response
    {
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['week', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'staff' => ['nullable', 'integer'],
            'show' => ['nullable', Rule::in(['all', 'flagged', 'not_approved'])],
        ]);
        $isMonth = ($filters['period'] ?? 'week') === 'month';
        $date = CarbonImmutable::parse($filters['date'] ?? today());
        $from = $isMonth ? $date->startOfMonth() : $date->startOfWeek(CarbonImmutable::MONDAY);
        $to = $isMonth ? $date->endOfMonth() : $from->addDays(6);
        $staffId = isset($filters['staff']) ? (int) $filters['staff'] : null;
        $show = $filters['show'] ?? 'all';

        $records = $this->attendanceService->list($from, $to, $location, $staffId)
            ->when($show === 'flagged', fn ($records) => $records->filter(fn (array $record) => $record['flags'] !== []))
            ->when($show === 'not_approved', fn ($records) => $records->filter(fn (array $record) => in_array($record['status']['value'] ?? null, ['open', 'incomplete', 'ready'])))
            ->values();

        return Inertia::render('attendance/index', [
            'period' => [
                'type' => $isMonth ? 'month' : 'week',
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'previous' => ($isMonth ? $from->subMonth() : $from->subWeek())->toDateString(),
                'next' => ($isMonth ? $from->addMonth() : $from->addWeek())->toDateString(),
            ],
            'filters' => ['staff' => $staffId, 'show' => $show],
            'staff' => Staff::query()->knownAt($location)->orderBy('name')->get(['id', 'name']),
            'records' => $records,
        ]);
    }
}
