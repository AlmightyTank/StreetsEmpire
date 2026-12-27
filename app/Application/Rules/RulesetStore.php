<?php
declare(strict_types=1);
namespace App\Application\Rules;
use App\Domain\Rules\ActivationGate;
use App\Domain\Rules\CanonicalJson as C;
use App\Domain\Rules\LiveRules;
use App\Domain\Rules\RulesetRevision as R;
use App\Domain\Empire\EmpireFixture;
use App\Domain\Empire\RewardFixture;
use App\Domain\Empire\ScoutFixture;
use App\Domain\Empire\IncomeFixture;
use App\Domain\Empire\ProductionFixture;
use App\Domain\Empire\ConsumptionFixture;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\CatalogFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Competition\EncounterFixture;
use App\Domain\Competition\SkirmishFixture;
use Illuminate\Support\Facades\DB;

final class RulesetStore
{
    public function importReference(): int
    {
        if (PHP_SAPI !== 'cli' || !in_array(app()->environment(),['local','testing'],true)) {
            throw new \LogicException('Reference import is closed development only.');
        }
        [$manifest,$approval]=R::reference(base_path());
        return DB::transaction(function () use ($manifest,$approval): int {
            $id=$this->persist($manifest,'reference');
            $bytes=C::encode($approval);
            DB::table('rule_approvals')->insertOrIgnore([
                'ruleset_id'=>$id,'record_id'=>$approval->recordId,
                'record_hash'=>hash('sha256',$bytes),'canonical_record'=>$bytes,
            ]);
            $row=DB::table('rule_approvals')->where('ruleset_id',$id)->first();
            if (!$row || $row->record_id!==$approval->recordId || $row->canonical_record!==$bytes
                || !hash_equals(hash('sha256',$bytes),$row->record_hash)) {
                throw new \LogicException('Stored approval differs from pinned record.');
            }
            return $id;
        },1);
    }

    public function synthetic(bool $empireFixture=false,bool $rewardFixture=false,bool $scoutFixture=false,bool $incomeFixture=false,bool $productionFixture=false,bool $consumptionFixture=false,bool $retentionFixture=false,bool $purchaseFixture=false,bool $saleFixture=false): int
    {
        $this->requireTestDatabase();
        if ((int)$empireFixture+(int)$rewardFixture+(int)$scoutFixture+(int)$incomeFixture+(int)$productionFixture+(int)$consumptionFixture+(int)$retentionFixture+(int)$purchaseFixture+(int)$saleFixture>1) { throw new \InvalidArgumentException('Choose one fixture revision.'); }
        $manifest=$saleFixture ? SaleFixture::manifest() : ($purchaseFixture ? PurchaseFixture::manifest() : ($retentionFixture ? RetentionFixture::manifest() : ($consumptionFixture ? ConsumptionFixture::manifest() : ($productionFixture ? ProductionFixture::manifest() : ($incomeFixture ? IncomeFixture::manifest() : ($scoutFixture ? ScoutFixture::manifest() : ($rewardFixture ? RewardFixture::manifest() : ($empireFixture ? EmpireFixture::manifest() : R::synthetic()))))))));
        return DB::transaction(fn()=>$this->persist($manifest,'synthetic'),1);
    }

    /** Catalog-only import; deliberately excluded from round fixture verification. */
    public function importSyntheticCatalog(): int
    {
        $this->requireTestDatabase();
        return DB::transaction(fn()=>$this->persist(CatalogFixture::manifest(),'synthetic'),1);
    }

    public function verifiedCatalog(int $id): string
    {
        $this->requireTestDatabase();
        $row=DB::table('rulesets')->where('id',$id)->first();
        if (!$row || $row->kind!=='synthetic' || $row->edition!=='synthetic-only' || $row->revision!==CatalogFixture::REVISION) {
            throw new \LogicException('Catalog revision unavailable.');
        }
        CatalogFixture::verify($row->canonical_manifest,$row->manifest_hash);
        return $row->manifest_hash;
    }

    /** Nonplayable competition overlay, not a round scheduling fixture. */
    public function importSyntheticEncounter(): int
    {
        $this->requireTestDatabase();
        return DB::transaction(fn()=>$this->persist(EncounterFixture::manifest(),'synthetic'),1);
    }

    public function verifiedEncounter(int $id): string
    {
        $this->requireTestDatabase();
        $row=DB::table('rulesets')->where('id',$id)->first();
        if (!$row || $row->kind!=='synthetic' || $row->edition!=='synthetic-only'
            || $row->revision!==EncounterFixture::REVISION || $row->canonical_manifest!==C::encode(EncounterFixture::manifest())
            || !hash_equals(EncounterFixture::hash(),$row->manifest_hash)) {
            throw new \LogicException('Untrusted competition fixture.');
        }
        return $row->manifest_hash;
    }

    /** Test outcome overlay; never a round scheduling fixture. */
    public function importSyntheticSkirmish(): int
    {
        $this->requireTestDatabase();
        return DB::transaction(fn()=>$this->persist(SkirmishFixture::manifest(),'synthetic'),1);
    }

    public function verifiedSkirmish(int $id): string
    {
        $this->requireTestDatabase();
        $row=DB::table('rulesets')->where('id',$id)->first();
        if (!$row || $row->kind!=='synthetic' || $row->edition!=='synthetic-only'
            || $row->revision!==SkirmishFixture::REVISION || $row->canonical_manifest!==C::encode(SkirmishFixture::manifest())
            || !hash_equals(SkirmishFixture::hash(),$row->manifest_hash)) {
            throw new \LogicException('Untrusted synthetic resolution fixture.');
        }
        return $row->manifest_hash;
    }

    public function verifiedSynthetic(int $id): string
    {
        $this->requireTestDatabase();
        $row=DB::table('rulesets')->where('id',$id)->first();
        $manifest=match($row?->revision) {
            EmpireFixture::REVISION=>EmpireFixture::manifest(),
            RewardFixture::REVISION=>RewardFixture::manifest(),
            ScoutFixture::REVISION=>ScoutFixture::manifest(),
            IncomeFixture::REVISION=>IncomeFixture::manifest(),
            ProductionFixture::REVISION=>ProductionFixture::manifest(),
            ConsumptionFixture::REVISION=>ConsumptionFixture::manifest(),
            RetentionFixture::REVISION=>RetentionFixture::manifest(),
            PurchaseFixture::REVISION=>PurchaseFixture::manifest(),
            SaleFixture::REVISION=>SaleFixture::manifest(),
            R::synthetic()->revision=>R::synthetic(),
            default=>throw new \LogicException('Unknown synthetic revision.'),
        };
        $expected=C::encode($manifest);
        if (!$row || $row->kind!=='synthetic' || $row->edition!=='synthetic-only'
            || $row->revision!==$manifest->revision || $row->canonical_manifest!==$expected
            || !hash_equals(hash('sha256',$expected),$row->manifest_hash)) {
            throw new \LogicException('Untrusted synthetic revision.');
        }
        return $row->manifest_hash;
    }

    /** Stores live rules once; the same revision can never be published with different values. */
    public function publishLive(string $json): int
    {
        if (PHP_SAPI!=='cli') { throw new \LogicException('Rules are published from the command line only.'); }
        $manifest=LiveRules::parse($json);
        if (!(new ActivationGate())->allowsLiveRound(json_decode($json,true,16,JSON_THROW_ON_ERROR),app()->environment())) {
            throw new \LogicException('Provisional rules cannot be published here; they must be approved first.');
        }
        return DB::transaction(fn()=>$this->persist($manifest,'live'),1);
    }

    /** @return array{hash:string,rules:\stdClass} */
    public function verifiedLive(int $id,?string $pinnedHash=null): array
    {
        $row=DB::table('rulesets')->where('id',$id)->first();
        if (!$row || $row->kind!=='live' || !hash_equals(hash('sha256',$row->canonical_manifest),$row->manifest_hash)
            || ($pinnedHash!==null && !hash_equals($pinnedHash,$row->manifest_hash))) {
            throw new \LogicException('Untrusted live rules.');
        }
        $rules=LiveRules::parse($row->canonical_manifest);
        if ($rules->revision!==$row->revision) { throw new \LogicException('Untrusted live rules.'); }
        return ['hash'=>$row->manifest_hash,'rules'=>$rules];
    }

    public function requireTestDatabase(): void
    {
        if (PHP_SAPI!=='cli' || !app()->environment('testing')
            || config('database.default')!=='pgsql'
            || config('database.connections.pgsql.host')!=='test-db'
            || DB::selectOne('select current_database() as name')->name!=='streetsempire_test') {
            throw new \LogicException('Synthetic rounds require dedicated disposable test DB.');
        }
    }

    private function persist(\stdClass $manifest,string $kind): int
    {
        $bytes=C::encode($manifest);
        $hash=hash('sha256',$bytes);
        DB::table('rulesets')->insertOrIgnore([
            'revision'=>$manifest->revision,'edition'=>$manifest->targetEdition,'kind'=>$kind,
            'manifest_hash'=>$hash,'canonical_manifest'=>$bytes,
        ]);
        $row=DB::table('rulesets')->where('revision',$manifest->revision)->first();
        if (!$row || $row->edition!==$manifest->targetEdition || $row->kind!==$kind
            || $row->canonical_manifest!==$bytes || !hash_equals($hash,$row->manifest_hash)) {
            throw new \LogicException('Immutable revision conflict.');
        }
        return (int)$row->id;
    }
}
