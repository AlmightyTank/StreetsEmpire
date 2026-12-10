<?php
declare(strict_types=1);
use Illuminate\Support\Facades\Route;
Route::view('/', 'foundation')->name('foundation');
Route::get('/ready', App\Http\Controllers\ReadinessController::class)->name('ready');
