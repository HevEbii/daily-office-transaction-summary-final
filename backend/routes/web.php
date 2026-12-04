<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'service' => 'Daily Office Transaction Summary API',
    'health' => url('/api/health'),
]));
