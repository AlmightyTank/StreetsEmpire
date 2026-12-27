<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Application\Rounds\LiveRoundService;
use Illuminate\View\View;

final class HomeController
{
    public function __invoke(LiveRoundService $rounds): View
    {
        return view('home', ['summary' => $rounds->summary(null), 'version' => trim((string) file_get_contents(base_path('VERSION')))]);
    }
}
