<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiImportRef;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Import\Model\WikiImportRefCursor;
use Nowo\WikiBundle\Import\Model\WikiImportRefRecord;
use Nowo\WikiBundle\Import\Model\WikiImportRefSummary;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicyInterface;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

use function array_chunk;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function count;
use function is_array;
use function max;
use function min;
use function strlen;

/**
 * 2.18 (#599): {@see WikiImportRefsInterface} over the import mapping table ({@see WikiImportRef}). Reads are plain
 * queries of the wiki's private manager, with no page ACL (audit ZVV-L4: the host filters or limits them to Manage); forget() deletes by primary key in one unit of the wiki's runner, without a
 * locking read (REQ-RUNTIME-003). Every id and source the SQL returns is compared again exactly (a folding collation
 * could match a look-alike). Stateless (REQ-RUNTIME-002, worker mode).
 *
 * @internal Use {@see WikiImportRefsInterface}
 */
final readonly class WikiImportRefs implements WikiImportRefsInterface
{
    /** Pages per delete chunk of forget(). */
    public const CHUNK = 500;

    /** Queries pageRefs() runs at most to fill its limit past look-alike rows (audit ZVV-L3). */
    public const READ_ROUNDS = 4;

    /**
     * @param bool $enabled `import_api.enabled`
     * @param WikiImportPolicyInterface $policy the host's decision for forget() (deny by default)
     * @param WikiTransactionRunner $runner the wiki's runner
     * @param WikiSpaceCreatorOnlyPolicyInterface $creatorOnly the creator-only rule (2.7)
     * @param bool $trashEnabled `trash.enabled`: the trash table exists, so pages in the trash can be told apart
     */
    public function __construct(
        private bool $enabled,
        private WikiImportPolicyInterface $policy,
        private WikiTransactionRunner $runner,
        private WikiSpaceCreatorOnlyPolicyInterface $creatorOnly,
        private bool $trashEnabled = true,
    ) {
    }

    /**
     * Audit ZVV-L3: the SQL may return look-alike rows (folding collation) that the exact comparison drops, so the read
     * over-fetches (twice `$limit`, doubled each round) and reads on after the last row read until `$limit` records are
     * found or the rows run out, at most {@see self::READ_ROUNDS} queries. The records past `$limit` are dropped: the
     * next page (cursor of the last record) reads them again. No page ACL is applied (audit ZVV-L4, see the interface).
     */
    public function pageRefs(array $spaceIds, string $source, ?array $pageIds = null, int $limit = 100, ?WikiImportRefCursor $cursor = null): array
    {
        $this->assertReadable($source);
        if ($spaceIds === [] || $pageIds === []) {
            return [];
        }
        $limit   = max(1, min(self::MAX_LIMIT, $limit));
        $spaces  = array_fill_keys($spaceIds, true);
        $pages   = $pageIds === null ? null : array_fill_keys($pageIds, true);
        $records = [];
        for ($round = 0, $batch = $limit * 2; $round < self::READ_ROUNDS; ++$round, $batch = min($batch * 2, 4 * self::MAX_LIMIT)) {
            $rows = $this->pageRefRows($spaceIds, $source, $pageIds, $batch, $cursor);
            foreach ($rows as $row) {
                // The keyset goes on after the last row read, kept or not.
                $cursor  = new WikiImportRefCursor((string) $row['spaceId'], (string) $row['pageId'], (string) $row['refId']);
                $spaceId = (string) $row['spaceId'];
                $pageId  = (string) $row['pageId'];
                if ($row['source'] !== $source || !isset($spaces[$spaceId]) || ($pages !== null && !isset($pages[$pageId]))) {
                    continue;
                }
                $records[] = $this->record($row, $spaceId, $pageId, $source);
                if (count($records) === $limit) {
                    return $records;
                }
            }
            if (count($rows) < $batch) {
                break;
            }
        }

        return $records;
    }

    /** No page ACL is applied (audit ZVV-L4, see the interface). */
    public function summary(array $spaceIds, string $source): array
    {
        $this->assertReadable($source);
        if ($spaceIds === []) {
            return [];
        }
        $query = $this->pageQuery($spaceIds, $source)
            ->select('IDENTITY(r.space) AS spaceId', 'r.source AS source', 'COUNT(r.id) AS pages')
            ->addSelect('SUM(CASE WHEN r.importRevisionId IS NULL THEN 1 ELSE 0 END) AS unknown')
            ->addSelect('SUM(CASE WHEN r.importRevisionId IS NOT NULL AND (IDENTITY(p.currentRevision) IS NULL OR IDENTITY(p.currentRevision) <> r.importRevisionId) THEN 1 ELSE 0 END) AS edited')
            ->groupBy('r.space')
            ->addGroupBy('r.source');
        if ($this->trashEnabled) {
            // @igor-ignore - a query builder made for this call by pageQuery(), never a shared service.
            $query->leftJoin(WikiTrashEntry::class, 't', 'WITH', 't.page = p')->andWhere('t.id IS NULL');
        }
        /** @var list<array{spaceId: string, source: string, pages: int|string, unknown: int|string|null, edited: int|string|null}> $rows */
        $rows   = $query->getQuery()->getArrayResult();
        $spaces = array_fill_keys($spaceIds, true);
        /** @var array<string, array{0: int, 1: int, 2: int}> $counts */
        $counts = [];
        foreach ($rows as $row) {
            $spaceId = (string) $row['spaceId'];
            // Look-alike sources of a folding collation are separate groups: only the exact one counts.
            if ($row['source'] !== $source || !isset($spaces[$spaceId])) {
                continue;
            }
            $count            = $counts[$spaceId] ?? [0, 0, 0];
            $counts[$spaceId] = [$count[0] + (int) $row['pages'], $count[1] + (int) $row['edited'], $count[2] + (int) $row['unknown']];
        }

        return array_map(static fn (array $count): WikiImportRefSummary => new WikiImportRefSummary($count[0], $count[1], $count[2]), $counts);
    }

    public function forget(string $spaceId, string $source, array $pageIds, ?WikiUserRef $actor = null): int
    {
        $space = $this->authorize($spaceId, $source, $actor);
        if ($pageIds === []) {
            return 0;
        }
        $table = $this->manager()->getClassMetadata(WikiImportRef::class)->getTableName();

        try {
            // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
            return $this->runner->runOnConnection(function () use ($space, $source, $pageIds, $table): int {
                $deleted = 0;
                foreach (array_chunk(array_keys(array_fill_keys($pageIds, true)), self::CHUNK) as $chunk) {
                    $chunk = array_map(strval(...), $chunk);
                    $asked = array_fill_keys($chunk, true);
                    /** @var list<array{id: string, spaceId: string, source: string, kind: string, pageId: string}> $rows */
                    $rows = $this->manager()->createQueryBuilder()
                        ->select('r.id AS id', 'IDENTITY(r.space) AS spaceId', 'r.source AS source', 'r.kind AS kind', 'IDENTITY(r.page) AS pageId')
                        ->from(WikiImportRef::class, 'r')
                        ->where('r.space = :space AND r.source = :source AND r.kind IN (:kinds) AND IDENTITY(r.page) IN (:pages)')
                        ->setParameter('space', $space->getId())
                        ->setParameter('source', $source)
                        ->setParameter('kinds', [WikiImportRef::KIND_PAGE, WikiImportRef::KIND_FILE])
                        ->setParameter('pages', $chunk)
                        ->getQuery()
                        ->getArrayResult();
                    $ids = [];
                    foreach ($rows as $row) {
                        if ((string) $row['spaceId'] === $space->getId() && $row['source'] === $source && isset($asked[(string) $row['pageId']])) {
                            $ids[] = (string) $row['id'];
                        }
                    }
                    if ($ids !== []) {
                        $deleted += (int) $this->manager()->getConnection()->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
                    }
                }

                return $deleted;
            });
        } catch (TransientStorageFailure $failure) {
            throw new WikiImportException(WikiImportException::CONFLICT, $failure->retryAfterSeconds() ?? 1, $failure);
        }
    }

    /**
     * One keyset query of {@see self::pageRefs()}: at most `$batch` rows after the cursor.
     *
     * @param list<string> $spaceIds
     * @param list<string>|null $pageIds
     *
     * @return list<array{spaceId: string, source: string, pageId: string, refId: string, externalId: string, title: string, importRevisionId: string|null, currentRevisionId: string|null, archivedAt: DateTimeImmutable|null, sourceUpdatedAt: DateTimeImmutable|null, updatedAt: DateTimeImmutable, meta: array<string, scalar|null>|null, trashId?: string|null}>
     */
    private function pageRefRows(array $spaceIds, string $source, ?array $pageIds, int $batch, ?WikiImportRefCursor $cursor): array
    {
        $query = $this->pageQuery($spaceIds, $source)
            ->addSelect('r.id AS refId', 'r.externalId AS externalId', 'p.title AS title', 'r.importRevisionId AS importRevisionId', 'IDENTITY(p.currentRevision) AS currentRevisionId', 'p.archivedAt AS archivedAt', 'r.sourceUpdatedAt AS sourceUpdatedAt', 'r.updatedAt AS updatedAt', 'r.meta AS meta')
            ->orderBy('spaceId', 'ASC')
            ->addOrderBy('pageId', 'ASC')
            ->addOrderBy('refId', 'ASC')
            ->setMaxResults($batch);
        if ($pageIds !== null) {
            // @igor-ignore - a query builder made for this call by pageQuery(), never a shared service.
            $query->andWhere('IDENTITY(r.page) IN (:pages)')->setParameter('pages', $pageIds);
        }
        if ($cursor instanceof WikiImportRefCursor) {
            // @igor-ignore - a query builder made for this call by pageQuery(), never a shared service.
            $query->andWhere('IDENTITY(r.space) > :cs OR (IDENTITY(r.space) = :cs AND (IDENTITY(r.page) > :cp OR (IDENTITY(r.page) = :cp AND r.id > :cr)))')
                ->setParameter('cs', $cursor->spaceId)
                ->setParameter('cp', $cursor->pageId)
                ->setParameter('cr', $cursor->refId);
        }
        if ($this->trashEnabled) {
            // @igor-ignore - a query builder made for this call by pageQuery(), never a shared service.
            $query->addSelect('t.id AS trashId')->leftJoin(WikiTrashEntry::class, 't', 'WITH', 't.page = p');
        }
        /** @var list<array{spaceId: string, source: string, pageId: string, refId: string, externalId: string, title: string, importRevisionId: string|null, currentRevisionId: string|null, archivedAt: DateTimeImmutable|null, sourceUpdatedAt: DateTimeImmutable|null, updatedAt: DateTimeImmutable, meta: array<string, scalar|null>|null, trashId?: string|null}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return $rows;
    }

    /**
     * @param array{spaceId: string, source: string, pageId: string, refId: string, externalId: string, title: string, importRevisionId: string|null, currentRevisionId: string|null, archivedAt: DateTimeImmutable|null, sourceUpdatedAt: DateTimeImmutable|null, updatedAt: DateTimeImmutable, meta: array<string, scalar|null>|null, trashId?: string|null} $row
     */
    private function record(array $row, string $spaceId, string $pageId, string $source): WikiImportRefRecord
    {
        $import  = $row['importRevisionId'];
        $current = $row['currentRevisionId'] === null ? null : (string) $row['currentRevisionId'];
        $trashed = ($row['trashId'] ?? null) !== null;

        return new WikiImportRefRecord(
            (string) $row['refId'],
            $spaceId,
            $source,
            $row['externalId'],
            $pageId,
            $row['title'],
            $import,
            $current,
            $import === null ? null : $current !== $import,
            $row['archivedAt'] instanceof DateTimeImmutable || $trashed,
            $trashed,
            $row['sourceUpdatedAt'],
            $row['updatedAt'],
            is_array($row['meta']) ? $row['meta'] : [],
        );
    }

    /**
     * The page mappings of the source in the spaces, joined with their pages (the common part of the reads).
     *
     * @param list<string> $spaceIds
     */
    private function pageQuery(array $spaceIds, string $source): QueryBuilder
    {
        return $this->manager()->createQueryBuilder()
            ->select('IDENTITY(r.space) AS spaceId', 'r.source AS source', 'IDENTITY(r.page) AS pageId')
            ->from(WikiImportRef::class, 'r')
            ->join('r.page', 'p')
            ->where('IDENTITY(r.space) IN (:spaces) AND r.source = :source AND r.kind = :kind')
            ->setParameter('spaces', $spaceIds)
            ->setParameter('source', $source)
            ->setParameter('kind', WikiImportRef::KIND_PAGE);
    }

    /** The reads need the port on and a valid source; no policy (the host authorises before calling). */
    private function assertReadable(string $source): void
    {
        if (!$this->enabled) {
            throw new WikiImportException(WikiImportException::IMPORT_DISABLED);
        }
        if (!WikiImportRules::isSource($source)) {
            throw new WikiImportException(WikiImportException::INVALID_SOURCE);
        }
    }

    /**
     * forget(): the port on, a valid source, a space with exactly that id, and the creator-only rule and the host's
     * policy letting the actor import into it (fails closed: anything else deletes nothing).
     */
    private function authorize(string $spaceId, string $source, ?WikiUserRef $actor): WikiSpace
    {
        $this->assertReadable($source);
        $space = $spaceId !== '' && strlen($spaceId) <= 36 ? $this->manager()->find(WikiSpace::class, $spaceId) : null;
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId) {
            throw new WikiImportException(WikiImportException::SPACE_NOT_FOUND);
        }
        $snapshot = WikiSnapshots::space($space);
        if (!$this->creatorOnly->isSnapshotVisibleTo($actor, $snapshot) || !$this->policy->mayImport($actor, $snapshot, $source)) {
            throw new WikiImportException(WikiImportException::IMPORT_FORBIDDEN);
        }

        return $space;
    }

    private function manager(): EntityManagerInterface
    {
        return $this->runner->manager();
    }
}
