<?php
declare(strict_types=1);
use App\Http\Controllers\AccountController;
use App\Http\Controllers\HeadquartersController;
use App\Http\Controllers\HomeController;
use App\Http\Middleware\RequirePlayer;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::controller(AccountController::class)->group(function (): void {
    Route::get('/register', 'registerForm')->name('register');
    Route::post('/register', 'register');
    Route::get('/login', 'loginForm')->name('login');
    Route::post('/login', 'login');
    Route::middleware(RequirePlayer::class)->group(function (): void {
        Route::get('/account', 'show')->name('account');
        Route::get('/headquarters', [HeadquartersController::class, 'show'])->name('headquarters');
        Route::get('/join', [HeadquartersController::class, 'joinForm'])->name('join.form');
        Route::post('/join', [HeadquartersController::class, 'join'])->name('join');
        Route::post('/logout', 'logout')->name('logout');
    });
});
