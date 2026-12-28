<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Domain\Empire\CharacterTypes as C;
use App\Domain\Empire\EmpireName as N;
use App\Domain\Rules\ActivationGate;
use App\Domain\Rules\LiveRules;
use PHPUnit\Framework\TestCase;

final class CharacterTest extends TestCase
{
    public function test_six_types_each_have_a_bonus_and_a_penalty(): void
    {
        $types=C::describe(LiveRules::parse($this->json())->characters);
        self::assertSame(['Hustler','Bruiser','Warden','Organizer','Shadow','Kingpin'],array_column($types,'name'));
        foreach ($types as $t) { self::assertNotEmpty($t['good']);self::assertNotEmpty($t['bad']); }
        // Each effect has a different specialist, and every one is somebody's weakness.
        $best=$worst=[];
        foreach (C::EFFECTS as $label) {
            $v=array_map(fn($t)=>$t['good'][$label]??$t['bad'][$label]??0,$types);
            $best[]=array_keys($v,max($v));$worst[]=min($v);
        }
        self::assertSame([['TYPE-01'],['TYPE-04'],['TYPE-02'],['TYPE-03'],['TYPE-05']],$best);
        self::assertLessThan(0,max($worst));
    }

    public function test_unfair_or_malformed_types_are_refused(): void
    {
        $change=function (\Closure $f): bool { $m=json_decode($this->json());$f($m->characters);return LiveRules::valid($m); };
        self::assertTrue($change(fn($c)=>null));
        self::assertFalse($change(fn($c)=>$c->{'TYPE-01'}->percent->income=0),'no bonus');
        self::assertFalse($change(function ($c) { $c->{'TYPE-06'}->percent->spying=0; }),'no penalty');
        self::assertFalse($change(fn($c)=>$c->{'TYPE-01'}->percent->income=51));
        self::assertFalse($change(fn($c)=>$c->{'TYPE-01'}->percent->income=8.5));
        self::assertFalse($change(fn($c)=>$c->{'TYPE-01'}->percent->luck=5));
        self::assertFalse($change(function ($c) { unset($c->{'TYPE-01'}->percent->spying); }));
        self::assertFalse($change(fn($c)=>$c->{'TYPE-01'}->name='Bruiser'));
        self::assertFalse($change(fn($c)=>$c->{'TYPE-01'}->name='<b>'));
        self::assertFalse($change(fn($c)=>$c->{'TYPE-7'}=clone $c->{'TYPE-01'}));
        // At least as good as the Hustler at everything.
        self::assertFalse($change(function ($c) { $c->{'TYPE-06'}->percent=(object)['income'=>8,'recruiting'=>2,'attack'=>-8,'defence'=>4,'spying'=>0]; }));
        $m=json_decode($this->json());unset($m->characters);self::assertFalse(LiveRules::valid($m));
        $m=json_decode($this->json());$m->schemaVersion=1;self::assertFalse(LiveRules::valid($m));
    }

    public function test_drafted_types_are_not_allowed_in_production(): void
    {
        $m=json_decode($this->json(),true);$gate=new ActivationGate();
        self::assertSame([true,false],[$gate->allowsLiveRound($m,'local'),$gate->allowsLiveRound($m)]);
        $m['status']='approved';self::assertTrue($gate->allowsLiveRound($m));
        // The only difference from the approved rules is the types.
        $old=json_decode(file_get_contents(__DIR__.'/../../rules/live/SE-LIVE-0002.json'),true);
        self::assertSame([$old['initial'],$old['ordinaryTurns']],[$m['initial'],$m['ordinaryTurns']]);
    }

    public function test_effect_arithmetic(): void
    {
        foreach ([[0,8,0],[1,8,1],[12,8,12],[13,8,14],[250,8,270],[250,-4,240],[1,-50,0],[99,-3,96],[100,0,100],[6148914691236517200,50,9223372036854775800]] as [$in,$p,$out]) {
            self::assertSame($out,C::apply($in,$p),"$in $p%");
        }
        foreach ([[-1,5],[10,51],[10,-51],[PHP_INT_MAX,1]] as [$in,$p]) {
            try { C::apply($in,$p);self::fail("$in $p"); } catch (\DomainException) { self::assertTrue(true); }
        }
    }

    public function test_empire_names(): void
    {
        foreach (['Night Owls'=>'Night Owls',"  O'Malley's   Crew "=>"O'Malley's Crew",'7th-Street'=>'7th-Street','Abc'=>'Abc',str_repeat('A',24)=>str_repeat('A',24),'Rooted'=>'Rooted'] as $in=>$out) {
            self::assertSame($out,N::clean((string)$in));
        }
        foreach (['','ab',"a'b",str_repeat('A',25),"Tab\tName","Line\nBreak",'<b>Bold</b>','Ünder','-Dash','Dash-','Admin','The Admin','M o d','System Crew','StreetsEmpire HQ',"A\0bc",str_repeat(' ',500)] as $bad) {
            self::assertNull(N::clean($bad),json_encode($bad));
        }
        self::assertSame(N::key('Night Owls'),N::key("NIGHT-O'wls"));
    }

    private function json(): string { return file_get_contents(__DIR__.'/../../rules/live/SE-LIVE-0003.json'); }
}
