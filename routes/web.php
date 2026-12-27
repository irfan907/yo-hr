<?php

use App\Modules\Attendance\AttendanceController;
use App\Modules\Attendance\KioskController;
use App\Modules\Attendance\RecordsController;
use App\Modules\Attendance\RequestsController;
use App\Modules\Business\BusinessSettingsController;
use App\Modules\Business\LocationsController;
use App\Modules\Business\ManagersController;
use App\Modules\Business\TestToolsController;
use App\Modules\Pay\PayController;
use App\Modules\Rota\RotaController;
use App\Modules\Staff\PayTypesController;
use App\Modules\Staff\StaffController;
use App\Modules\Staff\StaffPagesController;
use Illuminate\Support\Facades\Route;

// The admin panel is everything under /admin, with its login pages set in config/fortify.php.
Route::redirect('/', '/admin');

// Only the owner
Route::middleware(['auth', 'can:owner'])->prefix('admin')->group(function () {
    Route::get('settings/business', [BusinessSettingsController::class, 'edit'])->name('business-settings.edit');
    Route::put('settings/business', [BusinessSettingsController::class, 'update'])->name('business-settings.update');

    Route::get('locations', [LocationsController::class, 'index'])->name('locations.index');
    Route::post('locations', [LocationsController::class, 'store'])->name('locations.store');
    Route::patch('locations/{location}/status', [LocationsController::class, 'updateStatus'])->name('locations.status');

    Route::get('managers', [ManagersController::class, 'index'])->name('managers.index');
    Route::post('managers', [ManagersController::class, 'store'])->name('managers.store');
    Route::put('managers/{manager}', [ManagersController::class, 'update'])->name('managers.update');
    Route::post('managers/{manager}/invite', [ManagersController::class, 'invite'])->name('managers.invite');

    Route::patch('staff/{staff}/status', [StaffController::class, 'updateStatus'])->name('staff.status');

    // Only on test copies. In production these answer "not found".
    Route::get('test-tools', [TestToolsController::class, 'edit'])->name('test-tools.edit');
    Route::put('test-tools/time', [TestToolsController::class, 'updateTime'])->name('test-tools.time');
    Route::put('test-tools/place', [TestToolsController::class, 'updatePlace'])->name('test-tools.place');
});

// The owner, and managers for the staff of their locations
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('/', [LocationsController::class, 'choose'])->name('home');

    Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
    Route::get('staff/create', [StaffController::class, 'create'])->name('staff.create');
    Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
    Route::get('staff/{staff}', [StaffController::class, 'edit'])->middleware('can:view-staff,staff')->name('staff.edit');
    Route::delete('staff/{staff}/locations/{location}', [StaffController::class, 'removeLocation'])->middleware(['can:open-location,location', 'can:view-staff,staff', 'can:manage-work-of,staff'])->withoutScopedBindings()->name('staff.remove-location');
    Route::post('staff/{staff}/pay', [StaffController::class, 'changePay'])->middleware(['can:view-staff,staff', 'can:manage-pay', 'can:manage-work-of,staff'])->name('staff.pay');

    Route::middleware(['can:view-staff,staff', 'can:edit-staff,staff'])->group(function () {
        Route::put('staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
        Route::post('staff/{staff}/invite', [StaffController::class, 'invite'])->name('staff.invite');
        Route::post('staff/{staff}/pin', [StaffController::class, 'createPin'])->name('staff.pin.store');
        Route::delete('staff/{staff}/pin', [StaffController::class, 'removePin'])->name('staff.pin.destroy');
        Route::put('staff/{staff}/kiosk-mode', [StaffController::class, 'updateKioskMode'])->name('staff.kiosk-mode');
    });
});

// Everything one location manages. A shift, record, photo or pay type of another location is "not found".
Route::middleware(['auth', 'can:open-location,location'])->prefix('admin/locations/{location}')->scopeBindings()->group(function () {
    Route::get('settings', [LocationsController::class, 'edit'])->name('locations.edit');
    Route::put('settings', [LocationsController::class, 'update'])->name('locations.update');
    Route::get('history', [LocationsController::class, 'history'])->name('locations.history');

    Route::get('rota', [RotaController::class, 'index'])->name('rota.index');
    Route::post('rota/copy', [RotaController::class, 'copyLastWeek'])->name('rota.copy');
    Route::post('rota/publish', [RotaController::class, 'publish'])->name('rota.publish');
    Route::put('rota/off', [RotaController::class, 'updateOff'])->name('rota.off');
    Route::post('shifts', [RotaController::class, 'store'])->name('shifts.store');
    Route::put('shifts/{shift}', [RotaController::class, 'update'])->name('shifts.update');
    Route::delete('shifts/{shift}', [RotaController::class, 'destroy'])->name('shifts.destroy');

    Route::get('today', [AttendanceController::class, 'today'])->name('attendance.today');
    Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
    Route::put('attendance/approve', [RecordsController::class, 'approveMany'])->name('records.approve-many');
    Route::put('attendance/early-starts', [RecordsController::class, 'answerEarlyStarts'])->name('records.early-starts');
    Route::get('attendance/create', [RecordsController::class, 'create'])->name('records.create');
    Route::post('attendance', [RecordsController::class, 'store'])->name('records.store');
    Route::get('attendance/photos/{photo}', [KioskController::class, 'photo'])->name('attendance-photos.show');
    Route::get('attendance/{record}', [RecordsController::class, 'show'])->name('records.show');
    Route::put('attendance/{record}', [RecordsController::class, 'update'])->name('records.update');
    Route::put('attendance/{record}/approve', [RecordsController::class, 'approve'])->name('records.approve');
    Route::put('attendance/{record}/reopen', [RecordsController::class, 'reopen'])->name('records.reopen');
    Route::put('attendance/{record}/location', [RecordsController::class, 'move'])->name('records.move');

    Route::middleware('can:manage-pay')->group(function () {
        Route::get('pay-types', [PayTypesController::class, 'index'])->name('pay-types.index');
        Route::post('pay-types', [PayTypesController::class, 'store'])->name('pay-types.store');
        Route::post('pay-types/copy', [PayTypesController::class, 'copy'])->name('pay-types.copy');
        Route::put('pay-types/{payType}', [PayTypesController::class, 'update'])->name('pay-types.update');
        Route::patch('pay-types/{payType}/status', [PayTypesController::class, 'updateStatus'])->name('pay-types.status');

        Route::get('pay', [PayController::class, 'index'])->name('pay.index');
        Route::get('pay/export', [PayController::class, 'export'])->name('pay.export');
        Route::post('pay/finalise', [PayController::class, 'finalise'])->name('pay.finalise');
        Route::delete('pay/finalise', [PayController::class, 'undoFinalise'])->name('pay.undo-finalise');
        // People who used to work here still have pay here, so PayController checks these two itself.
        Route::put('pay/{staff}/overtime', [PayController::class, 'approveOvertime'])->withoutScopedBindings()->middleware('can:manage-work-of,staff')->name('pay.overtime');
        Route::put('pay/{staff}/part-month', [PayController::class, 'updatePartMonth'])->withoutScopedBindings()->middleware('can:manage-work-of,staff')->name('pay.part-month');
    });

    // Some requests could be about several locations, so RequestsController checks this one itself.
    Route::put('requests/{staffRequest}', [RequestsController::class, 'update'])->withoutScopedBindings()->name('requests.update');
});

// Public pages opened from an email
Route::middleware('throttle:30,1')->group(function () {
    Route::get('admin/invite/{code}', [ManagersController::class, 'showInvite'])->name('manager-invite');
    Route::post('admin/invite/{code}', [ManagersController::class, 'acceptInvite'])->name('manager-invite.accept');

    Route::get('invite/{code}', [StaffPagesController::class, 'invite'])->name('staff-invite');
    Route::get('staff-password/{token}', [StaffPagesController::class, 'editPassword'])->name('staff-password.edit');
    Route::post('staff-password', [StaffPagesController::class, 'updatePassword'])->name('staff-password.update');
    Route::inertia('staff-password-done', 'auth/staff-password-done')->name('staff-password.done');
});

require __DIR__.'/settings.php';
