<?php
declare(strict_types=1);
namespace App\Http\Middleware;

use App\Application\Identity\AuthenticationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Private pages: checks the stored session grant on every request, then shares the account with the page. */
final class RequirePlayer
{
    public function __construct(private readonly AuthenticationService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = $this->auth->currentAccount();
        if ($account === null) { return redirect()->route('login')->with('notice', 'Please log in to continue.'); }
        $request->attributes->set('account', $account);
        view()->share('player', $account);
        return $next($request);
    }
}
