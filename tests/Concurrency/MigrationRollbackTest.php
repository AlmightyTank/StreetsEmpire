<?php
declare(strict_types=1);
namespace Tests\Concurrency;

use App\Application\Alliance\AdministrationService;
use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\InvitationService;
use App\Application\Alliance\VisibilityService;
use App\Application\Competition\EncounterService;
use App\Application\Empire\ProductionService;
use App\Application\Empire\PurchaseService;
use App\Application\Empire\RetentionService;
use App\Application\Empire\RewardService;
use App\Application\Empire\SaleService;
use App\Application\Empire\ScoutService;
use App\Application\Rounds\LiveRoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterFixture;
use App\Domain\Competition\SkirmishFixture;
use App\Domain\Store\SalePolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedSchema;
use Tests\TestCase;

/** Rolling back must never destroy player data. */
final class MigrationRollbackTest extends TestCase
{
    use IsolatedSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchema();
        $this->migrateSchema();
    }

    protected function tearDown(): void
    {
        try { $this->closeSchema(); }
        finally { parent::tearDown(); }
    }

    public function test_empty_database_rolls_back_and_forward(): void
    {
        $tables=$this->counts();
        $this->artisan('migrate:rollback',['--force'=>true])->assertExitCode(0);
        self::assertSame(['migrations'],array_keys($this->counts()));
        $this->migrateSchema();
        self::assertSame($tables,$this->counts());
    }

    public function test_accounts_alone_survive_a_full_rollback(): void
    {
        $this->accounts('Survivor',2);
        $before=DB::table('accounts')->orderBy('id')->get()->toArray();
        $this->assertRollbackRefused('Account data exists');
        self::assertEquals($before,DB::table('accounts')->orderBy('id')->get()->toArray());
        $this->migrateSchema();
        self::assertEquals($before,DB::table('accounts')->orderBy('id')->get()->toArray());
    }

    public function test_every_migration_refuses_to_drop_its_data(): void
    {
        $this->populate();
        $counts=$this->counts();
        // Only views and an index over other tables: nothing to lose.
        $dataless=['2026_12_12_000020_create_synthetic_history.php'];
        $files=glob(database_path('migrations/*.php'));
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            if (in_array(basename($file),$dataless,true)) { continue; }
            $migration=require $file;
            try {
                DB::transaction(fn()=>$migration->down(),1);
                self::fail(basename($file).' rolled back over existing data.');
            } catch (QueryException $e) {
                self::assertStringContainsString('forward migration required',$e->getMessage(),basename($file));
            }
            self::assertSame($counts,$this->counts(),basename($file));
        }
        $this->assertRollbackRefused('Live round data exists');
        self::assertSame($counts,array_replace($this->counts(),['migrations'=>$counts['migrations']]));
        $this->migrateSchema();
        self::assertSame($counts,$this->counts());
    }

    private function assertRollbackRefused(string $reason): void
    {
        try { $this->artisan('migrate:rollback',['--force'=>true])->run();self::fail('Rollback succeeded over existing data.'); }
        catch (QueryException $e) { self::assertStringContainsString($reason,$e->getMessage()); }
    }

    /** @return array<string,int> row count of every table in this schema */
    private function counts(): array
    {
        $out=[];
        foreach (DB::select('select tablename from pg_tables where schemaname=current_schema() order by tablename') as $t) {
            $out[$t->tablename]=DB::table($t->tablename)->count();
        }
        return $out;
    }

    /** Puts at least one row behind every migration, using the real services wherever one exists. */
    private function populate(): void
    {
        DB::table('jobs')->insert(['queue'=>'default','payload'=>'{}','attempts'=>0,'available_at'=>0,'created_at'=>0]);
        [$round,$e]=$this->activeRound('Holder',3);
        $rules=new RulesetStore();$now=$this->clock();
        (new LiveRoundService($rules))->schedule(file_get_contents(base_path('rules/live/SE-LIVE-0001.json')),$now+60,$now+600,$now+3600,10);
        $catalog=SalePolicy::catalogHash();
        $this->as('Holder0',function ($auth) use ($rules,$round,$e,$catalog): void {
            $rev=fn()=>$this->revision($e[0]);
            self::assertNotNull((new RewardService($rules,$auth))->vote($round,$rev(),'fill-vote-000001','A'));
            self::assertNotNull((new ProductionService($rules,$auth))->produce($round,$rev(),'fill-produce-0001',1));
            self::assertNotNull((new ScoutService($rules,$auth))->scout($round,$rev(),'fill-scout-000001','ACT-001',1));
            self::assertNotNull((new RetentionService($rules,$auth))->checkpoint($round,$rev(),0));
            self::assertNotNull((new PurchaseService($rules,$auth))->buy($round,$rev(),'fill-buy-00000001',$catalog,'STORE-004','RES-006',1));
            self::assertNotNull((new SaleService($rules,$auth))->sell($round,$rev(),'fill-sell-0000001',$catalog,'STORE-004','RES-006',1));
            $rule=$rules->importSyntheticEncounter();$at=$rev();
            $q=(new EncounterService($rules,$auth))->record($round,$e[1],$at,0,'fill-encounter-01','PVP-002',$rule,EncounterFixture::hash());
            self::assertNotNull($q);
            // A skirmish needs a vehicle, which costs more than a test player can earn. This one row is
            // written directly, with triggers off, purely so there is skirmish history to protect.
            DB::transaction(function () use ($rules,$round,$e,$at,$q): void {
                DB::statement('SET LOCAL session_replication_role = replica');
                DB::table('empire_skirmish_receipts')->insert([
                    'round_id'=>$round,'empire_id'=>$e[0],'event_id'=>DB::table('empire_events')->where('empire_id',$e[0])->max('id'),
                    'encounter_id'=>$q['id'],'target_empire_id'=>$e[1],'target_revision'=>0,'requested_revision'=>$at,'result_revision'=>$at+1,
                    'occurred_epoch'=>$q['occurred_epoch'],'resolution_ruleset_id'=>$rules->importSyntheticSkirmish(),'resolution_hash'=>SkirmishFixture::hash(),
                    'outcome'=>'TEST_NO_EFFECT','turn_cost'=>2,'turn_before'=>5,'turn_after'=>3,'participation_version'=>1,'participation_payload'=>'{}',
                ]);
            },1);
        });
        // Alliance history: holder 1 founds, holder 2 is invited, joins and is removed.
        $founded=$this->as('Holder1',function ($auth) use ($rules,$round,$e): array {
            $a=(new AllianceFoundationService($rules,$auth))->appendFixture($round,null,'fixture_create',null,2,0,'fill-create-00001');
            self::assertNotNull($a);
            $i=(new InvitationService($rules,$auth))->issue($round,$a['alliance_id'],$e[2],2,0,0,0,'fill-invite-00001');
            self::assertNotNull($i);
            self::assertNotNull((new VisibilityService($rules,$auth))->append($round,$a['alliance_id'],'message_send',2,0,0,-1,'fill-message-0001',body:'Hello'));
            return [$a['alliance_id'],$i['invitation_id']];
        });
        $this->as('Holder2',fn($auth)=>self::assertNotNull((new InvitationService($rules,$auth))->resolve($round,$founded[1],'accept',0,2,0,0,0,'fill-accept-00001')));
        $this->as('Holder1',fn($auth)=>self::assertNotNull((new AdministrationService($rules,$auth))->remove($round,$founded[0],$e[2],2,1,0,0,'fill-remove-00001')));
    }
}
