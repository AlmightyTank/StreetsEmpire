<?php
declare(strict_types=1);
use Illuminate\Support\Facades\Route;
Route::view('/', 'foundation', ['version' => trim((string) file_get_contents(base_path('VERSION')))])->name('foundation');
