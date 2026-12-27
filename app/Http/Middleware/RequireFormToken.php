<?php
declare(strict_types=1);
namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/** Every form needs its token. The framework would also accept a same-origin browser header instead of one. */
final class RequireFormToken extends PreventRequestForgery
{
    protected $addHttpCookie = false;

    protected function hasValidOrigin($request): bool
    {
        return false;
    }
}
