<?php

use App\Modules\Attendance\AttendanceController;
use App\Modules\Attendance\KioskController;
use App\Modules\Attendance\RecordsController;
use App\Modules\Attendance\RequestsController;
use App\Modules\Business\BusinessSettingsController;
use App\Modules\Business\LocationsController;
use App\Modules\Business\TestToolsController;
use App\Modules\Pay\PayController;
use App\Modules\Rota\RotaController;
use App\Modules\Staff\PayTypesController;
use App\Modules\Staff\StaffController;
use App\Modules\Staff\StaffPagesController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// The admin panel is everything under /admin, with its login pages set in config/fortify.php.
Route::redirect('/', '/admin');

// Business
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('settings/business', [BusinessSettingsController::class, 'edit'])->name('business-settings.edit');
    Route::put('settings/business', [BusinessSettingsController::class, 'update'])->name('business-settings.update');

    Route::get('locations', [LocationsController::class, 'index'])->name('locations.index');
    Route::post('locations', [LocationsController::class, 'store'])->name('locations.store');
    Route::put('locations/{location}', [LocationsController::class, 'update'])->name('locations.update');
    Route::patch('locations/{location}/status', [LocationsController::class, 'updateStatus'])->name('locations.status');
    Route::post('locations/{location}/kiosk', [KioskController::class, 'store'])->name('kiosk.store');
    Route::delete('kiosks/{kiosk}', [KioskController::class, 'destroy'])->name('kiosk.destroy');

    // Only on test copies. In production these answer "not found".
    Route::get('test-tools', [TestToolsController::class, 'edit'])->name('test-tools.edit');
    Route::put('test-tools/time', [TestToolsController::class, 'updateTime'])->name('test-tools.time');
    Route::put('test-tools/place', [TestToolsController::class, 'updatePlace'])->name('test-tools.place');
});

// Staff
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
    Route::get('staff/create', [StaffController::class, 'create'])->name('staff.create');
    Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
    Route::get('staff/{staff}', [StaffController::class, 'edit'])->name('staff.edit');
    Route::put('staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
    Route::post('staff/{staff}/pay', [StaffController::class, 'changePay'])->name('staff.pay');
    Route::post('staff/{staff}/invite', [StaffController::class, 'invite'])->name('staff.invite');
    Route::post('staff/{staff}/pin', [StaffController::class, 'createPin'])->name('staff.pin.store');
    Route::delete('staff/{staff}/pin', [StaffController::class, 'removePin'])->name('staff.pin.destroy');
    Route::patch('staff/{staff}/status', [StaffController::class, 'updateStatus'])->name('staff.status');

    Route::get('pay-types', [PayTypesController::class, 'index'])->name('pay-types.index');
    Route::post('pay-types', [PayTypesController::class, 'store'])->name('pay-types.store');
    Route::put('pay-types/{payType}', [PayTypesController::class, 'update'])->name('pay-types.update');
    Route::patch('pay-types/{payType}/status', [PayTypesController::class, 'updateStatus'])->name('pay-types.status');
});

// Rota
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('rota', [RotaController::class, 'index'])->name('rota.index');
    Route::post('rota/copy', [RotaController::class, 'copyLastWeek'])->name('rota.copy');
    Route::post('rota/publish', [RotaController::class, 'publish'])->name('rota.publish');
    Route::put('rota/off', [RotaController::class, 'updateOff'])->name('rota.off');
    Route::post('shifts', [RotaController::class, 'store'])->name('shifts.store');
    Route::put('shifts/{shift}', [RotaController::class, 'update'])->name('shifts.update');
    Route::delete('shifts/{shift}', [RotaController::class, 'destroy'])->name('shifts.destroy');
});

// Pay
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('attendance/pay', [PayController::class, 'index'])->name('pay.index');
    Route::get('attendance/pay/export', [PayController::class, 'export'])->name('pay.export');
    Route::post('attendance/pay/finalise', [PayController::class, 'finalise'])->name('pay.finalise');
    Route::put('attendance/pay/{staff}/overtime', [PayController::class, 'approveOvertime'])->name('pay.overtime');
    Route::put('attendance/pay/{staff}/part-month', [PayController::class, 'updatePartMonth'])->name('pay.part-month');
});

// Attendance
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('/', [AttendanceController::class, 'today'])->name('home');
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
    Route::put('requests/{staffRequest}', [RequestsController::class, 'update'])->name('requests.update');
});

// The shared tablet. There is no login: the device's cookie and the person's PIN are checked each time.
// A tablet stays open longer than a session lasts, so it can't use the usual form token. The PIN does that job.
Route::middleware('throttle:120,1')->withoutMiddleware(PreventRequestForgery::class)->group(function () {
    Route::get('kiosk', [KioskController::class, 'show'])->name('kiosk.show');
    Route::post('kiosk/pin', [KioskController::class, 'checkPin'])->name('kiosk.pin');
    Route::post('kiosk/clock', [KioskController::class, 'clock'])->name('kiosk.clock');
});

// Public pages that staff open from an email
Route::middleware('throttle:30,1')->group(function () {
    Route::get('invite/{code}', [StaffPagesController::class, 'invite'])->name('staff-invite');
    Route::get('staff-password/{token}', [StaffPagesController::class, 'editPassword'])->name('staff-password.edit');
    Route::post('staff-password', [StaffPagesController::class, 'updatePassword'])->name('staff-password.update');
    Route::inertia('staff-password-done', 'auth/staff-password-done')->name('staff-password.done');
});

require __DIR__.'/settings.php';
