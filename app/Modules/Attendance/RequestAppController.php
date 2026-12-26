<?php

namespace App\Modules\Attendance;

use App\Enums\RequestType;
use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\StaffRequest;
use App\Modules\Business\TestTools;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The staff app's Requests screen.
 */
class RequestAppController extends Controller
{
    public function __construct(private RequestService $requestService, private ClockService $clockService) {}

    public function index(#[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        return response()->json([
            'today' => today()->toDateString(),
            'types' => array_map(fn (RequestType $type) => [
                'value' => $type->value,
                'label' => $type->label(),
                'needs_time' => $type->setsTime(),
            ], $this->typesToChoose()),
            'requests' => StaffRequest::query()
                ->where('staff_id', $staff->id)
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn (StaffRequest $request) => [
                    ...$request->only(['id', 'time', 'message', 'owner_note']),
                    'type' => $request->type->label(),
                    'day' => $request->day->toDateString(),
                    'status' => ['value' => $request->status->value, 'label' => $request->status->label()],
                ]),
        ]);
    }

    public function store(Request $request, #[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $needsTime = RequestType::tryFrom($request->string('type')->value())?->setsTime() ?? false;
        $validated = $request->validate([
            'type' => ['required', Rule::enum(RequestType::class)->only($this->typesToChoose())],
            'day' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.today()->toDateString()],
            'time' => [$needsTime ? 'required' : 'nullable', 'date_format:H:i'],
            'message' => ['required', 'string', 'max:500'],
        ], ['message.required' => 'Say briefly what happened.', 'time.required' => 'Enter the correct time.', 'day.before_or_equal' => 'The day can’t be in the future.']);

        $this->requestService->send($staff, [
            'type' => RequestType::from($validated['type']),
            'day' => $validated['day'],
            'time' => $validated['time'] ?? null,
            'message' => $validated['message'],
        ]);

        return $this->index($staff);
    }

    /**
     * After a failed location check. Answers with the new Home screen.
     */
    public function storeLocation(Request $request, #[CurrentUser('staff')] Staff $staff): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['clock-in', 'clock-out'])],
            'without_shift' => ['boolean'],
            'location_id' => ['nullable', 'integer'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'required_with:latitude', 'numeric', 'min:0'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);
        $position = isset($validated['latitude']) ? TestTools::position([
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
            'accuracy' => (float) $validated['accuracy'],
        ]) : null;

        $this->requestService->clockProvisionally(
            $staff,
            $validated['action'] === 'clock-in',
            $position,
            $request->boolean('without_shift'),
            isset($validated['location_id']) ? (int) $validated['location_id'] : null,
            $validated['message'] ?? null,
        );

        return response()->json($this->clockService->home($staff));
    }

    /**
     * Failed location checks are sent from Home, not chosen from a list.
     *
     * @return list<RequestType>
     */
    private function typesToChoose(): array
    {
        return [RequestType::ForgotClockIn, RequestType::ForgotClockOut, RequestType::BreakWrong, RequestType::Other];
    }
}
