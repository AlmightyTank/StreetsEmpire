<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Application\Empire\HeadquartersReader;
use App\Application\Rounds\JoinService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class HeadquartersController
{
    public function show(Request $request, HeadquartersReader $reader): View|RedirectResponse
    {
        $empire = $reader->read((int) $request->attributes->get('account')->id);
        return $empire === null ? redirect()->route('account') : view('headquarters', ['empire' => $empire]);
    }

    public function join(Request $request, JoinService $join): RedirectResponse
    {
        // The form names the round, so an old page can never join a different one.
        $round = filter_var($request->post('round'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return match ($round === false ? 'closed' : $join->join($round, (int) $request->attributes->get('account')->id)) {
            'joined' => redirect()->route('headquarters')->with('notice', 'You joined the round. Your empire is ready.'),
            'already' => redirect()->route('headquarters'),
            'full' => redirect()->route('account')->withErrors('This round is full.'),
            'closed' => redirect()->route('account')->withErrors('This round is not open for joining.'),
        };
    }
}
