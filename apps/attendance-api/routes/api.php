<?php

use App\Http\Controllers\Api\KioskController;
use Illuminate\Support\Facades\Route;

// Stateless routes under /attendance/api (prefix set in bootstrap/app.php): no browser
// session and no CSRF. Registered kiosks authenticate with their device token.
Route::get('/healthz', fn () => ['status' => 'ok']);

Route::middleware(['kiosk', 'throttle:kiosk'])->prefix('v1')->group(function () {
    Route::get('/terminal', [KioskController::class, 'terminal']);
    Route::post('/verification-sessions', [KioskController::class, 'store']);
    Route::get('/verification-sessions/{id}', [KioskController::class, 'show'])->whereUuid('id');
});
