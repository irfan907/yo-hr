<?php

use App\Modules\Business\BusinessSettingsController;
use Illuminate\Support\Facades\Route;

// Becomes the Today screen in step 9 of the build plan.
Route::redirect('/', '/settings/business')->name('home');

// Business
Route::middleware('auth')->group(function () {
    Route::get('settings/business', [BusinessSettingsController::class, 'edit'])->name('business-settings.edit');
    Route::put('settings/business', [BusinessSettingsController::class, 'update'])->name('business-settings.update');
});

require __DIR__.'/settings.php';
