<?php

namespace App\Modules\Business;

use App\Http\Controllers\Controller;
use App\Models\Location;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TestToolsController extends Controller
{
    public function __construct()
    {
        abort_unless(TestTools::isEnabled(), 404);
    }

    public function edit(): Response
    {
        return Inertia::render('business/test-tools', [
            'now' => now()->format('Y-m-d\TH:i'),
            'isPretendingTime' => TestTools::isPretendingTime(),
            'place' => TestTools::place(),
            'locations' => Location::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function updateTime(Request $request): RedirectResponse
    {
        $time = $request->validate(['time' => ['nullable', 'date_format:Y-m-d\TH:i']])['time'] ?? null;
        TestTools::pretendTime($time ? CarbonImmutable::parse($time) : null);

        return $this->backToTools($time ? 'Pretend time set.' : 'Back to the real time.');
    }

    public function updatePlace(Request $request): RedirectResponse
    {
        $places = ['far_away', 'inaccurate', ...Location::query()->pluck('id')->map(strval(...))];
        $place = $request->validate(['place' => ['nullable', 'string', Rule::in($places)]])['place'] ?? null;
        TestTools::pretendPlace($place);

        return $this->backToTools('Pretend place saved.');
    }

    private function backToTools(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('test-tools.edit');
    }
}
