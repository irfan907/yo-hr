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

    public function today(Request $request): Response
    {
        $locationId = $request->validate(['location' => ['nullable', 'integer']])['location'] ?? null;
        $locationId = $locationId === null ? null : (int) $locationId;

        return Inertia::render('attendance/today', [
            'now' => now()->format('H:i'),
            'day' => today()->toDateString(),
            'locationId' => $locationId,
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'groups' => $this->attendanceService->today($locationId),
            'requests' => $this->attendanceService->openRequests($locationId),
            'toCheck' => $this->attendanceService->toCheck($locationId),
        ]);
    }

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['week', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'staff' => ['nullable', 'integer'],
            'location' => ['nullable', 'integer'],
            'show' => ['nullable', Rule::in(['all', 'flagged', 'not_approved'])],
        ]);
        $isMonth = ($filters['period'] ?? 'week') === 'month';
        $date = CarbonImmutable::parse($filters['date'] ?? today());
        $from = $isMonth ? $date->startOfMonth() : $date->startOfWeek(CarbonImmutable::MONDAY);
        $to = $isMonth ? $date->endOfMonth() : $from->addDays(6);
        $staffId = isset($filters['staff']) ? (int) $filters['staff'] : null;
        $locationId = isset($filters['location']) ? (int) $filters['location'] : null;
        $show = $filters['show'] ?? 'all';

        $records = $this->attendanceService->list($from, $to, ['staff' => $staffId, 'location' => $locationId])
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
            'filters' => ['staff' => $staffId, 'location' => $locationId, 'show' => $show],
            'staff' => Staff::query()->orderBy('name')->get(['id', 'name']),
            'locations' => Location::query()->orderBy('name')->get(['id', 'name']),
            'records' => $records,
        ]);
    }
}
