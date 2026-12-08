<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CorrectionController;
use Illuminate\Support\Facades\Route;

// Portal API, served by the gateway under https://localhost:9443/attendance/api/ (loopback
// only). Laravel applies the 'web' group (session cookie, CSRF via X-XSRF-TOKEN) to this file.
Route::prefix('attendance/api')->group(function () {
    Route::prefix('v1')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::get('/me', [AuthController::class, 'me']);

        Route::middleware('role')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/me/attendance', [AttendanceController::class, 'mine']);
            Route::get('/reference', [AttendanceController::class, 'reference']);
            Route::get('/corrections', [CorrectionController::class, 'index']);
            Route::post('/corrections', [CorrectionController::class, 'store']);
        });
        Route::middleware('role:supervisor,hr')->group(function () {
            Route::post('/corrections/{id}/decision', [CorrectionController::class, 'decide'])->whereNumber('id');
            Route::post('/manual-events', [AttendanceController::class, 'storeManual']);
        });
        Route::middleware('role:supervisor,hr,admin,auditor')->group(function () {
            Route::get('/reports/attendance', [AttendanceController::class, 'report']);
            Route::get('/reports/attendance.csv', [AttendanceController::class, 'exportCsv']);
        });
        Route::middleware('role:hr,admin')->group(function () {
            Route::get('/leave', [AdminController::class, 'leave']);
            Route::get('/registry', [AdminController::class, 'registry']);
            Route::get('/shifts', [AdminController::class, 'shifts']);
        });
        Route::middleware('role:hr')->post('/leave', [AdminController::class, 'storeLeave']);
        Route::middleware('role:admin')->group(function () {
            Route::get('/terminals', [AdminController::class, 'terminals']);
            Route::post('/terminals', [AdminController::class, 'storeTerminal']);
            Route::post('/terminals/{id}/{status}', [AdminController::class, 'setTerminalStatus'])
                ->whereUuid('id')->whereIn('status', ['disable', 'enable']);
            Route::get('/sites', [AdminController::class, 'sites']);
            Route::post('/sites', [AdminController::class, 'storeSite']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::post('/users', [AdminController::class, 'storeUser']);
            Route::post('/users/{id}/active', [AdminController::class, 'setUserActive'])->whereNumber('id');
        });
        Route::middleware('role:admin,auditor')->get('/audit', [AdminController::class, 'audit']);
    });
});
