<?php

namespace App\Modules\Attendance;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\StaffRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The owner's answers to staff requests. They are listed on Today.
 */
class RequestsController extends Controller
{
    public function update(Request $request, Location $location, StaffRequest $staffRequest, RequestService $requestService): RedirectResponse
    {
        abort_unless(StaffRequest::query()->at($location)->whereKey($staffRequest->id)->exists(), 404);
        Gate::authorize('manage-work-of', $staffRequest->staff);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'reject'])],
            'time' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $note = $validated['note'] ?? null;

        $validated['decision'] === 'accept'
            ? $requestService->accept($staffRequest, $location, $validated['time'] ?? null, $note)
            : $requestService->reject($staffRequest, $location, $note);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Request {$staffRequest->status->value}."]);

        return back();
    }
}
