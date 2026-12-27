<?php

namespace App\Http\Middleware;

use App\Models\BusinessSetting;
use App\Models\Location;
use App\Modules\Business\TestTools;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $settings = BusinessSetting::current();
        $location = $request->route('location');

        return [
            ...parent::share($request),
            'brand' => [
                'name' => $settings->brand_name,
                'logoUrl' => $settings->logoUrl(),
            ],
            'currency' => $settings->currency->value,
            // The one being managed, from the page's address, and the ones to switch to.
            'location' => $location instanceof Location ? $location->only(['id', 'name', 'is_active']) : null,
            'locationChoices' => fn () => $request->user() ? Location::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'hasTestTools' => TestTools::isEnabled(),
            'auth' => [
                'user' => $request->user(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
