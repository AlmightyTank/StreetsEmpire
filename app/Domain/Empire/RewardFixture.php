<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class RewardFixture
{
    public const REVISION='SE-SYNTHETIC-REWARDS-01';
    public static function manifest(): \stdClass
    {
        $m=EmpireFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'SE-REWARD-01 synthetic test policies only'];
        $m->rewards=(object)[
            'inactivitySeconds'=>RewardPolicy::INACTIVITY_SECONDS,'inactivityTurns'=>RewardPolicy::INACTIVITY_TURNS,
            'inactivityEligibility'=>'latest verified successful login during active round, previous login required; once per login per round',
            'pollTurns'=>RewardPolicy::POLL_TURNS,'pollId'=>'SYNTHETIC-POLL-01','pollChoices'=>['A','B'],
            'pollEligibility'=>'one vote per active empire per round; active window only',
            'overflow'=>'reconcile ordinary turns first; discard excess reward and consume eligibility even at cap',
            'payoutMin'=>1,'payoutMax'=>99,'payoutRounding'=>'floor crew share; remainder retained; pure arithmetic only',
        ];
        return $m;
    }
}
