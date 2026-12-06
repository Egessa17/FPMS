<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'app')->name('app');

Route::get('/deployment-status', fn () => response()->json([
    'revision' => preg_match('/^[a-f0-9]{40}$/D', config('hosting.revision')) ? config('hosting.revision') : null,
])->header('Cache-Control', 'no-store'))->name('deployment.status');
