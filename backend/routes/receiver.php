<?php

use App\Http\Controllers\ReceiverController;
use Illuminate\Support\Facades\Route;

// Week 14 (DR-13): served only by the receiver process (DOTS_RECEIVER_ENABLED=true
// in .env.receiver). The API process answers 404 here.
Route::middleware('surface:receiver')->group(function () {
    Route::get('/health', [ReceiverController::class, 'health']);
    Route::post('/inbox', [ReceiverController::class, 'inbox']);
});
