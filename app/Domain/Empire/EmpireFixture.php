<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class EmpireFixture
{
    public const REVISION = 'SE-SYNTHETIC-EMPIRE-01';
    public const STOCK = ['RES-003'=>1,'RES-004'=>1,'RES-005'=>10,'RES-006'=>1,'RES-007'=>1,'RES-008'=>0,'RES-009'=>0,'RES-010'=>1,'RES-011'=>0,'RES-012'=>0,'RES-013'=>0];

    public static function manifest(): \stdClass
    {
        return (object)[
            'schemaVersion'=>1, 'revision'=>self::REVISION, 'targetEdition'=>'synthetic-only',
            'kind'=>'synthetic', 'live_activation'=>false,
            'provenance'=>(object)['status'=>'P','source'=>'SE-EMPIRE-01 synthetic integrity fixture, not July initialization'],
            'initial'=>(object)['cashCents'=>10000,'turns'=>0,'city'=>'CITY-001','crewMorale'=>100,'enforcerMorale'=>100,'payoutPercent'=>35,'stock'=>(object)self::STOCK],
            'ordinaryTurns'=>(object)['grant'=>OrdinaryTurns::GRANT,'intervalSeconds'=>OrdinaryTurns::INTERVAL,'cap'=>OrdinaryTurns::CAP,'phase'=>'round-start-fixture-only'],
        ];
    }

    public static function equipmentTotal(array $stock): int
    {
        $total=0;
        foreach (['RES-010','RES-011','RES-012','RES-013'] as $id) {
            if (!isset($stock[$id]) || !is_int($stock[$id])) { throw new \DomainException('Invalid equipment stock.'); }
            $total=CheckedAmount::add($total,$stock[$id]);
        }
        return $total;
    }
}
