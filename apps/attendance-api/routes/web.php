<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CardController;
use App\Http\Controllers\Api\CardReviewController;
use App\Http\Controllers\Api\CorrectionController;
use App\Http\Controllers\Api\EntraAuthController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\RegistrationController;
use Illuminate\Support\Facades\Route;

// Portal API, served by the gateway under https://localhost:9443/attendance/api/ (loopback
// only). Laravel applies the 'web' group (session cookie, CSRF via X-XSRF-TOKEN) to this file.
Route::prefix('attendance/api')->group(function () {
    Route::prefix('v1')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/auth/options', [AuthController::class, 'options']);
        // Microsoft Entra ID sign-in (browser navigations, answered with redirects).
        Route::middleware('throttle:entra')->group(function () {
            Route::get('/auth/entra/redirect', [EntraAuthController::class, 'redirect']);
            Route::get('/auth/entra/callback', [EntraAuthController::class, 'callback']);
        });
        // Self-registration (approved by HR or an administrator).
        Route::get('/registrations/departments', [RegistrationController::class, 'departments']);
        Route::middleware('throttle:registration')->post('/registrations', [RegistrationController::class, 'store']);

        Route::middleware('role')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/me/attendance', [AttendanceController::class, 'mine']);
            Route::get('/reference', [AttendanceController::class, 'reference']);
            Route::get('/corrections', [CorrectionController::class, 'index']);
            Route::post('/corrections', [CorrectionController::class, 'store']);
            Route::middleware('throttle:credential-offer')->post('/me/credential-offer', [PeopleController::class, 'issueMine']);
        });
        Route::middleware('role:supervisor,hr')->group(function () {
            // Card clock-ins whose photo check needs a person.
            Route::get('/card-reviews', [CardReviewController::class, 'index']);
            Route::get('/card-reviews/{id}/photo', [CardReviewController::class, 'photo'])->whereUuid('id');
            Route::get('/card-reviews/{id}/reference-photo', [CardReviewController::class, 'reference'])->whereUuid('id');
            Route::post('/card-reviews/{id}/decision', [CardReviewController::class, 'decide'])->whereUuid('id');
            Route::post('/card-reviews/{id}/reopen', [CardReviewController::class, 'reopen'])->whereUuid('id');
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
            Route::get('/people', [PeopleController::class, 'employees']);
            Route::post('/people', [PeopleController::class, 'store']);
            Route::get('/people/unlinked-accounts', [PeopleController::class, 'unlinkedAccounts']);
            Route::post('/people/{employeeId}/credential-offer', [PeopleController::class, 'issue'])
                ->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::get('/registrations', [RegistrationController::class, 'index']);
            Route::get('/registrations/{id}/photo', [PhotoController::class, 'registration'])->whereNumber('id');
            // Employee photos for the face check at the kiosk (HR takes or confirms them in person).
            Route::get('/people/{employeeId}/photo', [PhotoController::class, 'show'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::post('/people/{employeeId}/photo', [PhotoController::class, 'capture'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::post('/people/{employeeId}/photo/decision', [PhotoController::class, 'decide'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            // Printed QR cards.
            Route::get('/people/{employeeId}/cards', [CardController::class, 'index'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::post('/people/{employeeId}/cards', [CardController::class, 'store'])->where('employeeId', '[A-Za-z0-9._-]{1,50}');
            Route::post('/people/{employeeId}/cards/{cardId}/reprint', [CardController::class, 'reprint'])
                ->where(['employeeId' => '[A-Za-z0-9._-]{1,50}', 'cardId' => '[A-Z0-9]{12}']);
            Route::post('/people/{employeeId}/cards/{cardId}/cancel', [CardController::class, 'cancel'])
                ->where(['employeeId' => '[A-Za-z0-9._-]{1,50}', 'cardId' => '[A-Z0-9]{12}']);
            Route::post('/registrations/{id}/decision', [RegistrationController::class, 'decide'])->whereNumber('id');
            Route::get('/entra/status', [PeopleController::class, 'entraStatus']);
            Route::post('/entra/sync', [PeopleController::class, 'entraSync']);
        });
        Route::middleware('role:hr')->post('/leave', [AdminController::class, 'storeLeave']);
        Route::middleware('role:admin')->group(function () {
            Route::get('/terminals', [AdminController::class, 'terminals']);
            Route::post('/terminals', [AdminController::class, 'storeTerminal']);
            Route::post('/terminals/{id}/{status}', [AdminController::class, 'setTerminalStatus'])
                ->whereUuid('id')->whereIn('status', ['disable', 'enable']);
            Route::get('/sites', [AdminController::class, 'sites']);
            Route::get('/settings/kiosk-shared-fields', [AdminController::class, 'kioskSharedFields']);
            Route::put('/settings/kiosk-shared-fields', [AdminController::class, 'updateKioskSharedFields']);
            Route::post('/sites', [AdminController::class, 'storeSite']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::post('/users', [AdminController::class, 'storeUser']);
            Route::post('/users/{id}/active', [AdminController::class, 'setUserActive'])->whereNumber('id');
        });
        Route::middleware('role:admin,auditor')->get('/audit', [AdminController::class, 'audit']);
    });
});
