<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\LiveRoundService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class AccountController
{
    public function __construct(private readonly AuthenticationService $auth) {}

    public function registerForm(): View|RedirectResponse
    {
        // currentAccount() also clears an expired login, which would otherwise block a new one.
        return $this->auth->currentAccount() ? redirect()->route('account')
            : view('account.register', ['open' => config('game.registration_open') === true]);
    }

    public function register(Request $request, AccountService $accounts): RedirectResponse
    {
        if ($this->auth->currentAccount()) { return redirect()->route('account'); }
        [$name, $password, $again] = [$this->field($request, 'name'), $this->field($request, 'password'), $this->field($request, 'password_again')];
        $error = $password !== $again ? 'The two passwords do not match.' : match ($accounts->register($name, $password, (string) $request->ip())) {
            'created' => null,
            'closed' => 'Registration is closed.',
            'taken' => 'That name is taken. Try another.',
            'limited' => 'Too many registrations from your network. Try again in 15 minutes.',
            'invalid' => 'That name or password is not allowed. Check the rules beside each box.',
        };
        if ($error !== null) { return redirect()->route('register')->withErrors($error)->withInput(['name' => $name]); }
        if (!$this->auth->login($name, $password, (string) $request->ip())) {
            return redirect()->route('login')->with('notice', 'Account created. Please log in.');
        }
        return redirect()->route('account')->with('notice', 'Account created. Welcome!');
    }

    public function loginForm(): View|RedirectResponse
    {
        return $this->auth->currentAccount() ? redirect()->route('account') : view('account.login');
    }

    public function login(Request $request): RedirectResponse
    {
        if ($this->auth->currentAccount()) { return redirect()->route('account'); }
        $name = $this->field($request, 'name');
        if ($this->auth->login($name, $this->field($request, 'password'), (string) $request->ip())) { return redirect()->route('headquarters'); }
        // One message for every cause, so it never reveals whether a name exists or is suspended.
        return redirect()->route('login')->withInput(['name' => $name])
            ->withErrors('Wrong name or password. After 5 wrong tries, wait 15 minutes.');
    }

    public function logout(): RedirectResponse
    {
        $this->auth->logout();
        return redirect()->route('home')->with('notice', 'You are logged out.');
    }

    public function show(Request $request, LiveRoundService $rounds): View
    {
        return view('account.show', ['summary' => $rounds->summary((int) $request->attributes->get('account')->id)]);
    }

    private function field(Request $request, string $name): string
    {
        $value = $request->post($name);
        return is_string($value) ? $value : '';
    }
}
