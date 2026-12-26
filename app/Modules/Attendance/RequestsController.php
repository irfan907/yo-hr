<?php

namespace App\Modules\Attendance;

use App\Http\Controllers\Controller;
use App\Models\StaffRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The owner's answers to staff requests. They are listed on Today.
 */
class RequestsController extends Controller
{
    public function update(Request $request, StaffRequest $staffRequest, RequestService $requestService): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'reject'])],
            'time' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $note = $validated['note'] ?? null;

        $validated['decision'] === 'accept'
            ? $requestService->accept($staffRequest, $validated['time'] ?? null, $note)
            : $requestService->reject($staffRequest, $note);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Request {$staffRequest->status->value}."]);

        return back();
    }
}
