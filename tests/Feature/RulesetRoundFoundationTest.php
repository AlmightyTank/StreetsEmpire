<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Application\Identity\AccountService;
use App\Application\Rules\RulesetStore;
use App\Application\Rounds\RoundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Tests\TestCase;

final class RulesetRoundFoundationTest extends TestCase
{
    private bool $fixtureTransaction=false;
    protected function setUp(): void
    {
        parent::setUp();
        (new RulesetStore())->requireTestDatabase();
        self::assertSame(180007,(int)DB::selectOne("select current_setting('server_version_num') as version")->version);
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        $this->fixtureTransaction=true;
    }
    protected function tearDown(): void
    {
        if ($this->fixtureTransaction) { DB::rollBack(); }
        parent::tearDown();
    }
    private function denied(callable $mutation): void
    {
        try { DB::transaction($mutation,1); self::fail('Expected database rejection.'); }
        catch (QueryException $e) { self::assertNotEmpty($e->getCode()); }
    }
    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }
    public function test_pinned_reference_and_approval_are_immutable(): void
    {
        $store=new RulesetStore();
        $id=$store->importReference();
        self::assertSame($id,$store->importReference());
        self::assertSame(1,DB::table('rule_approvals')->where('ruleset_id',$id)->count());
        $this->denied(fn()=>DB::table('rulesets')->where('id',$id)->update(['canonical_manifest'=>'{}']));
        $this->denied(fn()=>DB::table('rule_approvals')->where('ruleset_id',$id)->delete());
        self::assertFalse((new RoundService($store))->allowsLiveActivation());
    }
    public function test_registration_capacity_and_revision_fence(): void
    {
        $store=new RulesetStore();
        $service=new RoundService($store);
        $now=$this->clock();
        $round=$service->scheduleSynthetic($now-10,$now+600,$now+900,$now+1800,1);
        $a=(new AccountService())->provisionLocal('RoundTesterOne','a long local passphrase');
        $b=(new AccountService())->provisionLocal('RoundTesterTwo','a long local passphrase');
        self::assertNull($service->reserveSynthetic($round,$a->id));
        self::assertTrue($service->advanceSynthetic($round,0));
        self::assertFalse($service->advanceSynthetic($round,0));
        self::assertFalse($service->advanceSynthetic($round,1));
        $reservation=$service->reserveSynthetic($round,$a->id);
        self::assertNotNull($reservation);
        self::assertSame($reservation,$service->reserveSynthetic($round,$a->id));
        self::assertNull($service->reserveSynthetic($round,$b->id));
        $this->denied(fn()=>DB::table('round_registrations')->insert(['round_id'=>$round,'account_id'=>$b->id]));
        $this->denied(fn()=>DB::table('rounds')->where('id',$round)->update(['capacity'=>2,'revision'=>2]));
        $this->denied(fn()=>DB::table('rounds')->where('id',$round)->update(['state'=>'FINALIZED','revision'=>2]));
        self::assertSame(1,DB::table('round_registrations')->where('round_id',$round)->count());
    }
    public function test_elapsed_registration_cannot_accept_and_synthetic_activation_is_forward_only(): void
    {
        $s=new RoundService(new RulesetStore());
        $now=$this->clock();
        $round=$s->scheduleSynthetic($now-120,$now-60,$now-30,$now+600,2);
        $a=(new AccountService())->provisionLocal('RoundTesterLate','a long local passphrase');
        self::assertTrue($s->advanceSynthetic($round,0));
        self::assertNull($s->reserveSynthetic($round,$a->id));
        self::assertTrue($s->advanceSynthetic($round,1));
        self::assertFalse($s->advanceSynthetic($round,2));
        self::assertFalse($s->allowsLiveActivation());
        $this->denied(fn()=>DB::table('rounds')->where('id',$round)->update(['state'=>'REGISTRATION','revision'=>3]));
    }
}
