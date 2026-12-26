<?php

use App\Modules\Business\BusinessSettingsController;
use App\Modules\Business\LocationsController;
use App\Modules\Staff\PayTypesController;
use App\Modules\Staff\StaffController;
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

// Staff
Route::middleware('auth')->group(function () {
    Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
    Route::get('staff/create', [StaffController::class, 'create'])->name('staff.create');
    Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
    Route::get('staff/{staff}', [StaffController::class, 'edit'])->name('staff.edit');
    Route::put('staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
    Route::post('staff/{staff}/pay', [StaffController::class, 'changePay'])->name('staff.pay');
    Route::patch('staff/{staff}/status', [StaffController::class, 'updateStatus'])->name('staff.status');

    Route::get('pay-types', [PayTypesController::class, 'index'])->name('pay-types.index');
    Route::post('pay-types', [PayTypesController::class, 'store'])->name('pay-types.store');
    Route::put('pay-types/{payType}', [PayTypesController::class, 'update'])->name('pay-types.update');
    Route::patch('pay-types/{payType}/status', [PayTypesController::class, 'updateStatus'])->name('pay-types.status');
});

require __DIR__.'/settings.php';
