<?php
declare(strict_types=1);
namespace App\Application\Competition;

use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterHistoryPolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

/** Internal read-only encounter history. No counterattack or settlement command. */
final class EncounterHistoryService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function page(int $round,int $after=0,int $limit=25,string $direction='all'): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || !EncounterHistoryPolicy::validPage($after,$limit,$direction)) { return null; }
        return DB::transaction(function () use ($round,$after,$limit,$direction): ?array {
            $context=$this->context($round);
            if (!$context) { return null; }
            [$r,$viewer]=$context;
            $rows=$this->scope($round,(int)$viewer->id,$direction)->where('id','>',$after)->orderBy('id')->limit($limit+1)->get();
            $now=EncounterEligibility::clock();$verified=[];$items=[];
            foreach ($rows as $enc) {
                [$item]=$this->project($r,(int)$viewer->id,$enc,$now,$verified);
                $items[]=$item;
            }
            return ['round_id'=>$round,'viewer_empire_id'=>(int)$viewer->id,'viewer_revision'=>(int)$viewer->revision]
                +EncounterHistoryPolicy::page($items,$after,$limit,$direction);
        },1);
    }

    /** Preserve the older actor-only status API, but use the verified projection. */
    public function outgoingStatus(int $round,int $encounter): ?string
    {
        $this->rules->requireTestDatabase();
        if (min($round,$encounter)<=0) { return null; }
        return DB::transaction(function () use ($round,$encounter): ?string {
            $context=$this->context($round);
            if (!$context) { return null; }
            [$r,$viewer]=$context;
            $enc=$this->scope($round,(int)$viewer->id,'outgoing')->where('id',$encounter)->first();
            if (!$enc) { return null; }
            $verified=[];
            [$item]=$this->project($r,(int)$viewer->id,$enc,EncounterEligibility::clock(),$verified);
            return $item['status'];
        },1);
    }

    public function counterReference(int $round,int $encounter,int $viewerRevision,int $opponentRevision): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$encounter)<=0 || min($viewerRevision,$opponentRevision)<0) { return null; }
        return DB::transaction(function () use ($round,$encounter,$viewerRevision,$opponentRevision): ?array {
            $context=$this->context($round);
            if (!$context) { return null; }
            [$r,$viewer]=$context;
            if ((int)$viewer->revision!==$viewerRevision) { return null; }
            $enc=$this->scope($round,(int)$viewer->id,'incoming')->where('id',$encounter)->first();
            if (!$enc) { return null; }
            $now=EncounterEligibility::clock();$verified=[];
            [$item,$actor,$target]=$this->project($r,(int)$viewer->id,$enc,$now,$verified);
            $reference=EncounterHistoryPolicy::counterReference($item,(int)$target->revision,(int)$actor->revision,$viewerRevision,$opponentRevision,
                RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends));
            return $reference===null?null:['round_id'=>$round,'viewer_empire_id'=>(int)$viewer->id]+$reference;
        },1);
    }

    private function context(int $round): ?array
    {
        // Exclusive round fence serializes all same-round economy/encounter changes.
        // Historical reading does not depend on current opponent account status.
        $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
        if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !in_array($r->state,['ACTIVE','CLOSING','FINALIZED','ARCHIVED'],true)) { return null; }
        $account=$this->auth->currentAccount();
        if (!$account) { return null; }
        $viewer=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->first();
        return $viewer?[$r,$viewer]:null;
    }

    private function scope(int $round,int $viewer,string $direction): \Illuminate\Database\Query\Builder
    {
        $q=DB::table('synthetic_encounters')->where('round_id',$round);
        if ($direction==='incoming') { return $q->where('target_empire_id',$viewer); }
        if ($direction==='outgoing') { return $q->where('actor_empire_id',$viewer); }
        return $q->where(fn($w)=>$w->where('actor_empire_id',$viewer)->orWhere('target_empire_id',$viewer));
    }

    private function project(object $r,int $viewer,object $enc,int $now,array &$verified): array
    {
        $round=(int)$r->id;
        if (!EncounterEligibility::validCompetition($this->rules,(int)$enc->competition_ruleset_id,$enc->competition_hash)) { throw new \DomainException('Invalid history fixture.'); }
        $participants=DB::table('empires')->where('round_id',$round)->whereIn('id',[$enc->actor_empire_id,$enc->target_empire_id])->orderBy('id')->sharedLock()->get()->keyBy('id');
        $a=$participants->get($enc->actor_empire_id);$b=$participants->get($enc->target_empire_id);
        if (!$a || !$b || (int)$a->account_id===(int)$b->account_id) { throw new \DomainException('Invalid history participants.'); }
        foreach ([[$a,(int)$enc->actor_revision],[$b,(int)$enc->target_revision]] as [$side,$rev]) {
            if (!isset($verified[$side->id])) {
                LedgerReader::verify($r,$side);
                $verified[$side->id]=true;
            }
            $event=DB::table('empire_events')->where('round_id',$round)->where('empire_id',$side->id)->where('revision',$rev)->first();
            if (!$event || (int)$event->occurred_epoch>(int)$enc->occurred_epoch) { throw new \DomainException('Invalid encounter revision reference.'); }
        }
        $receipt=DB::table('empire_skirmish_receipts')->where('encounter_id',$enc->id)->first([
            'round_id','empire_id','event_id','encounter_id','target_empire_id','target_revision','requested_revision','result_revision','occurred_epoch',
            'resolution_hash','outcome','turn_cost','participation_version',
        ]);
        // Full actor ledger above verifies outcome arithmetic, fixture and participation data.
        $record=self::numbers($enc,['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','occurred_epoch','turn_cost_reference','turns_charged']);
        $out=$receipt?self::numbers($receipt,['round_id','empire_id','event_id','encounter_id','target_empire_id','target_revision','requested_revision','result_revision','occurred_epoch','turn_cost','participation_version']):null;
        $item=EncounterHistoryPolicy::project($round,$viewer,$record,$out,(int)$a->revision,(int)$b->revision,(int)$r->starts,(int)$r->ends,$now,$r->state);
        return [$item,$a,$b];
    }

    private static function numbers(object $row,array $keys): array
    {
        $out=(array)$row;
        foreach ($keys as $key) { $out[$key]=(int)$out[$key]; }
        return $out;
    }
}
