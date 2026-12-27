<?php
declare(strict_types=1);
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up', then: function (): void {
        Illuminate\Support\Facades\Route::get('/ready', App\Http\Controllers\ReadinessController::class)->name('ready');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(App\Http\Middleware\SecurityHeaders::class);
        $middleware->web(replace: [Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class => App\Http\Middleware\RequireFormToken::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {})
    ->create();
