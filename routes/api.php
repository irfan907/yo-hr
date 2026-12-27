<?php

use App\Modules\Attendance\ClockAppController;
use App\Modules\Attendance\HoursAppController;
use App\Modules\Attendance\KioskController;
use App\Modules\Attendance\RequestAppController;
use App\Modules\Rota\RotaAppController;
use App\Modules\Staff\StaffAppController;
use Illuminate\Support\Facades\Route;

// The staff app. Installed apps update slowly, so don't remove or rename anything here.

Route::get('brand', [StaffAppController::class, 'brand']);

Route::middleware('throttle:staff-login')->group(function () {
    Route::get('invites/{code}', [StaffAppController::class, 'showInvite']);
    Route::post('invites/{code}/accept', [StaffAppController::class, 'acceptInvite']);
    Route::post('login', [StaffAppController::class, 'login']);
    Route::post('forgot-password', [StaffAppController::class, 'forgotPassword']);
});

// Staff tokens only. An admin session or token is refused.
Route::middleware('auth:staff')->group(function () {
    Route::get('me', [StaffAppController::class, 'me']);
    Route::post('push-token', [StaffAppController::class, 'savePushToken']);
    Route::post('logout', [StaffAppController::class, 'logout']);
    Route::get('home', [ClockAppController::class, 'show']);
    Route::post('clock-in', [ClockAppController::class, 'clockIn']);
    Route::post('clock-out', [ClockAppController::class, 'clockOut']);
    Route::post('break/start', [ClockAppController::class, 'startBreak']);
    Route::post('break/end', [ClockAppController::class, 'endBreak']);
    Route::get('hours', [HoursAppController::class, 'index']);
    Route::get('requests', [RequestAppController::class, 'index']);
    Route::post('requests', [RequestAppController::class, 'store']);
    Route::post('requests/location', [RequestAppController::class, 'storeLocation']);
    Route::get('rota', [RotaAppController::class, 'index']);

    // Kiosk mode: a tablet signed in as someone with permission, used by everyone with their PIN.
    Route::middleware('throttle:120,1')->group(function () {
        Route::get('kiosk', [KioskController::class, 'show']);
        Route::post('kiosk/on', [KioskController::class, 'turnOn']);
        Route::post('kiosk/off', [KioskController::class, 'turnOff']);
        Route::post('kiosk/pin', [KioskController::class, 'checkPin']);
        Route::post('kiosk/clock', [KioskController::class, 'clock']);
    });
});
