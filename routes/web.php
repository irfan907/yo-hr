<?php

use App\Modules\Business\BusinessSettingsController;
use App\Modules\Business\LocationsController;
use Illuminate\Support\Facades\Route;

// Becomes the Today screen in step 9 of the build plan.
Route::redirect('/', '/settings/business')->name('home');

// Business
Route::middleware('auth')->group(function () {
    Route::get('settings/business', [BusinessSettingsController::class, 'edit'])->name('business-settings.edit');
    Route::put('settings/business', [BusinessSettingsController::class, 'update'])->name('business-settings.update');

    Route::get('locations', [LocationsController::class, 'index'])->name('locations.index');
    Route::post('locations', [LocationsController::class, 'store'])->name('locations.store');
    Route::put('locations/{location}', [LocationsController::class, 'update'])->name('locations.update');
    Route::patch('locations/{location}/status', [LocationsController::class, 'updateStatus'])->name('locations.status');
});

require __DIR__.'/settings.php';
