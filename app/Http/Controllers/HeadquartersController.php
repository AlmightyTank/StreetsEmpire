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

    public function joinForm(Request $request, JoinService $join): View|RedirectResponse
    {
        $options = $join->options((int) $request->attributes->get('account')->id);
        return $options === null ? redirect()->route('headquarters') : view('join', $options);
    }

    public function join(Request $request, JoinService $join): RedirectResponse
    {
        // The form names the round, so an old page can never join a different one.
        $round = filter_var($request->post('round'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        [$name, $type] = [$request->post('name'), $request->post('type')];
        $name = is_string($name) ? $name : '';
        $result = $round === false ? 'closed'
            : $join->join($round, (int) $request->attributes->get('account')->id, $name, $type === null ? null : (is_string($type) ? $type : ''));
        $retry = fn (string $error) => redirect()->route('join.form')->withErrors($error)
            ->withInput(['name' => mb_substr(mb_scrub($name), 0, 100), 'type' => is_string($type) ? mb_substr(mb_scrub($type), 0, 20) : null]);
        return match ($result) {
            'joined' => redirect()->route('headquarters')->with('notice', 'You joined the round. Your empire is ready.'),
            'already' => redirect()->route('headquarters'),
            'type' => $retry('Choose a type for your empire.'),
            'name' => $retry('That empire name is not allowed. Check the rules under the box.'),
            'taken' => $retry('Another empire in this round has that name, or one very like it.'),
            'full' => redirect()->route('account')->withErrors('This round is full.'),
            'closed' => redirect()->route('account')->withErrors('This round is not open for joining.'),
        };
    }
}
