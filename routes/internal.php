<?php

use App\Http\Controllers\Api\AccessVerificationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Internal API for SIMRS CodeIgniter 3 Integration (Stateless, No CSRF)
|--------------------------------------------------------------------------
*/
Route::prefix('internal/v1')->middleware(['throttle:60,1'])->group(function () {
    Route::post('/access/verify', [AccessVerificationController::class, 'verify'])
        ->name('internal.access.verify');
});

