<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Domain\Empire\CheckedAmount;
use App\Domain\Empire\ConsumptionPolicy;
use Illuminate\Support\Facades\DB;

/** Internal second event of one economic transaction; never a standalone command. */
final class ConsumptionSettlement
{
    public static function apply(int $round,int $empire,int $action,int $preCrew,int $preEnforcers,int $turns,int $now): void
    {
        if (DB::transactionLevel()<1) { throw new \LogicException('Consumption requires action transaction.'); }
        $e=DB::table('empires')->where('round_id',$round)->where('id',$empire)->lockForUpdate()->first();
        $scope=fn(string $table)=>DB::table($table)->where('round_id',$round)->where('empire_id',$empire);
        $stock=$scope('empire_inventory')->orderBy('resource_id')->lockForUpdate()->pluck('quantity','resource_id')->map(fn($v)=>(int)$v)->all();
        $previous=$scope('empire_consumption_receipts')->orderByDesc('result_revision')->first();
        $carry=array_fill_keys(ConsumptionPolicy::RESOURCES,0);
        if ($previous) {
            $payload=json_decode($previous->payload,true,32,JSON_THROW_ON_ERROR);
            foreach ($carry as $asset=>$value) { $carry[$asset]=$payload['flows'][$asset]['carry_after']; }
        }
        $result=ConsumptionPolicy::settle($stock,$carry,$preCrew,$preEnforcers,$turns,(int)$e->payout_percent,(int)$e->crew_morale,(int)$e->enforcer_morale);
        $next=CheckedAmount::add((int)$e->revision,1);
        $event=DB::table('empire_events')->insertGetId([
            'round_id'=>$round,'empire_id'=>$empire,'revision'=>$next,'kind'=>'consume','occurred_epoch'=>$now,
            'boundary_before'=>$e->turn_boundary,'boundary_after'=>$e->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
        ]);
        DB::table('empire_consumption_receipts')->insert([
            'round_id'=>$round,'empire_id'=>$empire,'event_id'=>$event,'action_event_id'=>$action,'result_revision'=>$next,
            'payload'=>json_encode($result,JSON_THROW_ON_ERROR),
        ]);
        foreach ($result['flows'] as $asset=>$flow) {
            DB::table('empire_asset_deltas')->insert([
                'round_id'=>$round,'empire_id'=>$empire,'event_id'=>$event,'asset_id'=>$asset,
                'before_amount'=>$flow['stock_before'],'after_amount'=>$flow['stock_after'],'delta'=>-$flow['used'],
            ]);
            if ($scope('empire_inventory')->where('resource_id',$asset)->update(['quantity'=>$flow['stock_after']])!==1) { throw new \LogicException('Consumption inventory update denied.'); }
        }
        if (DB::table('empires')->where('round_id',$round)->where('id',$empire)->where('revision',$e->revision)
            ->update(['crew_morale'=>$result['crew_after'],'enforcer_morale'=>$result['enforcer_after'],'revision'=>$next])!==1) { throw new \LogicException('Stale consumption revision.'); }
    }

    public static function result(array $receipt,bool $enabled): array
    {
        if (!$enabled) { return $receipt; }
        $row=DB::table('empire_consumption_receipts')->where('round_id',$receipt['round_id'])->where('empire_id',$receipt['empire_id'])->where('action_event_id',$receipt['event_id'])->first();
        if (!$row) { throw new \LogicException('Consumption receipt missing.'); }
        $receipt['consumption']=json_decode($row->payload,true,32,JSON_THROW_ON_ERROR);
        $receipt['final_revision']=(int)$row->result_revision;
        return $receipt;
    }
}
