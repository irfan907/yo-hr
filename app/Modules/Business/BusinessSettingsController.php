<?php

namespace App\Modules\Business;

use App\Enums\Currency;
use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BusinessSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('business/settings', [
            'settings' => BusinessSetting::current()->only([
                'brand_name',
                'brand_colour',
                'currency',
            ]),
            'currencies' => array_map(fn (Currency $currency) => [
                'code' => $currency->value,
                'label' => $currency->label(),
            ], Currency::cases()),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'brand_name' => ['required', 'string', 'max:60'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
            'remove_logo' => ['boolean'],
            'brand_colour' => ['required', 'regex:/\A#[0-9a-f]{6}\z/i'],
            'currency' => ['required', Rule::enum(Currency::class)],
        ], [
            'brand_colour.regex' => 'Enter a colour code like #1d4ed8.',
        ]);

        unset($validated['logo'], $validated['remove_logo']);

        $settings = BusinessSetting::current()->fill($validated);
        $oldLogoPath = $settings->logo_path;

        if ($request->hasFile('logo')) {
            $newLogoPath = $request->file('logo')->store('logos', 'public');

            if ($newLogoPath === false) {
                throw ValidationException::withMessages(['logo' => 'The logo could not be saved. Try again.']);
            }

            $settings->logo_path = $newLogoPath;
        } elseif ($request->boolean('remove_logo')) {
            $settings->logo_path = null;
        }

        $settings->save();

        // Only remove the old logo once the change is safely saved.
        if ($oldLogoPath && $oldLogoPath !== $settings->logo_path) {
            Storage::disk('public')->delete($oldLogoPath);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Settings saved.']);

        return to_route('business-settings.edit');
    }
}
