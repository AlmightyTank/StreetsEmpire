<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Domain\Empire\OrdinaryTurns as T;
use App\Domain\Rounds\RoundPolicy as P;
use App\Domain\Rules\LiveRules;
use PHPUnit\Framework\TestCase;

final class LiveJoinPolicyTest extends TestCase
{
    public function test_first_turn_boundary(): void
    {
        self::assertSame([1000,1000,1000,1600,2200],array_map(fn(int $now)=>T::boundary(1000,$now,600),[0,1000,1599,1600,2799]));
        $this->expectException(\DomainException::class);
        T::boundary(1000,1000,0);
    }

    public function test_turns_follow_the_given_rules(): void
    {
        self::assertSame(['balance'=>25,'boundary'=>1300,'intervals'=>3,'granted'=>15,'discarded'=>0],T::reconcile(10,1000,1399,5,100,30));
        self::assertSame(['balance'=>30,'boundary'=>1900,'intervals'=>9,'granted'=>20,'discarded'=>25],T::reconcile(10,1000,1999,5,100,30));
        self::assertSame(T::reconcile(10,1000,9999),T::reconcile(10,1000,9999,T::GRANT,T::INTERVAL,T::CAP));
        $this->expectException(\DomainException::class);
        T::reconcile(31,1000,1000,5,100,30);
    }

    public function test_join_window(): void
    {
        foreach (['REGISTRATION','ACTIVE'] as $state) {
            self::assertSame([false,true,true,false],array_map(fn(int $now)=>P::canJoin($state,$now,10,20),[9,10,19,20]));
        }
        foreach (['SCHEDULED','CLOSING','FINALIZED','ARCHIVED'] as $state) { self::assertFalse(P::canJoin($state,15,10,20)); }
        self::assertTrue(P::validLiveSchedule(0,30,10,30,1));
        self::assertTrue(P::validLiveSchedule(0,5,10,30,1));
        foreach ([[10,30,10,30,1],[0,31,10,30,1],[0,0,10,30,1],[0,30,30,30,1],[0,30,10,30,0]] as $bad) { self::assertFalse(P::validLiveSchedule(...$bad)); }
    }

    public function test_approved_rules_keep_the_provisional_values(): void
    {
        [$old,$new]=array_map(fn($n)=>LiveRules::parse(file_get_contents(__DIR__."/../../rules/live/SE-LIVE-000$n.json")),[1,2]);
        self::assertSame(['provisional','approved'],[$old->status,$new->status]);
        self::assertEquals([$old->ordinaryTurns,$old->initial],[$new->ordinaryTurns,$new->initial]);
        $new->initial->city='CITY-002';
        self::assertFalse(LiveRules::valid($new));
    }
}
