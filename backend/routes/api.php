<?php

use App\Http\Controllers\Api\ApiController as A;
use App\Http\Controllers\Api\AuthController;
use App\Support\ApiError;
use Illuminate\Support\Facades\Route;

// Week 14: the whole API is served only by the API process (DR-13).
Route::middleware('surface:api')->group(function () {

// Public: health signals and sign-in only.
Route::get('/health', [A::class, 'health']);
// Week 16: queue worker and scheduler state for monitoring (states only, no counts).
Route::get('/health/workers', [A::class, 'workers']);
Route::post('/auth/login', [AuthController::class, 'login']);

// Any signed-in account (Week 14: Sanctum bearer token; role from the users table)
Route::middleware('role')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/config', [A::class, 'config']);
    Route::get('/dashboard', [A::class, 'dashboard']);
    Route::get('/transactions', [A::class, 'listTransactions']);
    Route::get('/summaries', [A::class, 'listSummaries']);
    Route::get('/summaries/{date}', [A::class, 'showSummary']);
    Route::get('/jobs', [A::class, 'jobs']);
    Route::get('/review-items', [A::class, 'reviewItems']);
});

// Office personnel and administrators record transactions
Route::middleware('role:staff,admin')->group(function () {
    Route::post('/transactions', [A::class, 'captureTransaction']);
    Route::patch('/transactions/{id}/status', [A::class, 'updateTransactionStatus']);
});

// Supervisors and administrators decide (force-regenerate: admin, checked in the controller)
Route::middleware('role:supervisor,admin')->group(function () {
    Route::post('/summaries/{date}/run', [A::class, 'runSummary']);
    Route::post('/summaries/{date}/acknowledge', [A::class, 'acknowledge']);
    Route::post('/review-items/{id}/resolve', [A::class, 'resolveReview']);
    Route::get('/logs', [A::class, 'logs']);
    Route::get('/audit', [A::class, 'audit']);
});

// Demo tools: disabled entirely with DOTS_DEV_TOOLS=false
Route::prefix('dev')->middleware(['devtools', 'role'])->group(function () {
    Route::get('/faults', [A::class, 'getFaults']);
    Route::put('/faults', [A::class, 'setFaults'])->middleware('role:admin');
    Route::post('/seed', [A::class, 'seed'])->middleware('role:admin');
});

});

Route::fallback(function () {
    throw new ApiError(404, 'NOT_FOUND', 'No route for '.request()->method().' /'.request()->path().'.');
});
