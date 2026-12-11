<?php
declare(strict_types=1);
namespace App\Domain\Rules;

final class RulesetRevision
{
    public const RC1 = 'SE-RC1-20261210';
    public const RC1_COMMIT = 'c6d2a1030cfacd3561d5251b59fdf7ce5ad60ee2';
    public const RC1_BLOB = '1ad13996f49ccd00ba022d5413a4aa716a9671c3';
    public const APPROVAL_BLOB = 'ea4d44b78634f9ca23d56f63e3e8fdd5db3e6e12';
    public const ROOT = 'docs/pw5-reconstruction/';
    public const CANDIDATE = self::ROOT.'v0.0K.6-ruleset-rc1.json';
    public const APPROVAL = self::ROOT.'v0.0K.6-owner-approval.json';

    public static function pinned(string $bytes, string $expected): void
    {
        if (!hash_equals($expected, sha1('blob '.strlen($bytes)."\0".$bytes))) {
            throw new \InvalidArgumentException('Pinned Git blob mismatch.');
        }
    }

    /** Read exact repository files. No arbitrary submitted manifest or approval is trusted. */
    public static function reference(string $root): array
    {
        $raw = self::read($root, self::CANDIDATE);
        $approvalRaw = self::read($root, self::APPROVAL);
        self::pinned($raw, self::RC1_BLOB);
        self::pinned($approvalRaw, self::APPROVAL_BLOB);
        $manifest = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        $approval = json_decode($approvalRaw, false, 64, JSON_THROW_ON_ERROR);
        if ($manifest->revision !== self::RC1 || $manifest->targetEdition !== 'pw5-july-2001'
            || $manifest->live_activation !== false || $approval->revision !== self::RC1
            || $approval->candidate->commit !== self::RC1_COMMIT || $approval->candidate->gitBlob !== self::RC1_BLOB
            || $approval->candidate->path !== self::CANDIDATE || $approval->constraints->liveDeploymentAuthorized !== false
            || $approval->scope !== 'provisional implementation targets only') {
            throw new \InvalidArgumentException('Reference approval mismatch.');
        }
        $ids = [];
        foreach ($manifest->gaps as $gap) {
            if ($gap->status !== 'open' || array_filter((array)$gap->fields, fn($v) => $v !== null)) {
                throw new \InvalidArgumentException('Unexpected resolved historical field.');
            }
            $ids[] = $gap->id;
        }
        if ($ids !== $approval->openGapGroups || count($ids) !== 15) { throw new \InvalidArgumentException('Gap mismatch.'); }
        foreach ($manifest->decisions as $i => $decision) {
            $a = $approval->decisions[$i] ?? null;
            if ($a === null || $a->id !== $decision->id || $a->proposal !== $decision->proposal
                || $a->scope !== $decision->scope || $a->status !== 'approved-provisional-implementation-target') {
                throw new \InvalidArgumentException('Decision mismatch.');
            }
        }
        if (count($manifest->decisions) !== 5 || count($approval->decisions) !== 5) { throw new \InvalidArgumentException('Decision count.'); }
        foreach ($manifest->evidence as $entry) {
            if ($entry->commit !== '5dd8f8cf5d8eb085ce769df08fdb49ed51d7866b') { throw new \InvalidArgumentException('Evidence commit mismatch.'); }
            self::pinned(self::read($root, $entry->path), $entry->gitBlob);
        }
        return [$manifest, $approval];
    }

    public static function synthetic(): \stdClass
    {
        return (object)[
            'schemaVersion'=>1, 'revision'=>'SE-SYNTHETIC-LIFECYCLE-01', 'targetEdition'=>'synthetic-only',
            'kind'=>'synthetic', 'live_activation'=>false,
            'provenance'=>(object)['status'=>'P','source'=>'SE-ROUND-01 lifecycle integrity fixture; no gameplay parameters'],
        ];
    }

    private static function read(string $root, string $path): string
    {
        if (!preg_match('~\Adocs/pw5-reconstruction/[A-Za-z0-9._-]+\z~D', $path)) { throw new \InvalidArgumentException('Invalid evidence path.'); }
        $bytes = file_get_contents(rtrim($root, '/').'/'.$path);
        if ($bytes === false) { throw new \RuntimeException('Missing pinned reference.'); }
        return $bytes;
    }
}
