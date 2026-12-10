<?php

use App\Http\Controllers\Api\CardController;
use App\Http\Controllers\Api\KioskController;
use Illuminate\Support\Facades\Route;

// Stateless routes under /attendance/api (prefix set in bootstrap/app.php): no browser
// session and no CSRF. Registered kiosks authenticate with their device token.
Route::get('/healthz', fn () => ['status' => 'ok']);

Route::middleware(['kiosk', 'throttle:kiosk'])->prefix('v1')->group(function () {
    Route::get('/terminal', [KioskController::class, 'terminal']);
    Route::post('/verification-sessions', [KioskController::class, 'store']);
    Route::get('/verification-sessions/{id}', [KioskController::class, 'show'])->whereUuid('id');
    // Printed QR cards: keys and refused cards for offline checks, and an online check.
    Route::get('/cards/trust', [CardController::class, 'trust']);
    Route::post('/cards/check', [CardController::class, 'check']);
    // Kiosk tablet app: clock-ins with card + photo, in batches (also sent late, after offline).
    Route::post('/card-clock-ins', [CardController::class, 'clockIns']);
});
