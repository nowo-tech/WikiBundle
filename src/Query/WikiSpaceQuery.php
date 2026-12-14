<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Query;

use Doctrine\ORM\QueryBuilder;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

use function array_flip;
use function in_array;

/**
 * 1.51: {@see WikiSpaceQueryInterface} on the wiki's entity manager (the private one when it is on). Stateless.
 *
 * 2.4 (`trash.enabled`): spaces in the trash are left out of {@see self::findSpaces()}, {@see self::countSpaces()} and
 * {@see self::findSpacesByIds()} (a host lists them through `WikiTrashService::entriesOf()`); {@see self::usage()} still
 * counts them, as archived spaces (they hold their pages and files until the retention purges them).
 */
final readonly class WikiSpaceQuery implements WikiSpaceQueryInterface
{
    /**
     * @param WikiTransactionRunner $runner gives the wiki's entity manager
     * @param bool $trashEnabled 2.4: `trash.enabled` (the trash columns of the spaces table exist only then)
     * @param bool $creatorOnlyEnabled 2.7: `creator_only.enabled` (the creator-only columns exist only then): the
     *                                 snapshots carry them and {@see WikiSpaceCriteria::$visibleTo} applies
     * @param WikiCreatorOnlyViewer $creatorOnlyViewer audit ZJO-1: the viewer's id, its class checked (none: nobody)
     */
    public function __construct(
        private WikiTransactionRunner $runner,
        private bool $trashEnabled = false,
        private bool $creatorOnlyEnabled = false,
        private WikiCreatorOnlyViewer $creatorOnlyViewer = new WikiCreatorOnlyViewer(),
    ) {
    }

    public function findSpaces(WikiSpaceCriteria $criteria, int $offset = 0, int $limit = 100): array
    {
        WikiQueryIds::paging($offset, $limit);
        if ($criteria->matchesNothing()) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->sorted($this->filtered($criteria)->select(...$this->fields()), $criteria->sort)
            ->addOrderBy('s.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $spaces = [];
        foreach ($rows as $row) {
            $space = WikiQueryRows::space($row);
            if ($this->matches($criteria, $space->id, $space->ownerScopeId) && $this->visible($criteria, $space->creatorOnly, $space->creatorId)) {
                $spaces[] = $space;
            }
        }

        return $spaces;
    }

    public function countSpaces(WikiSpaceCriteria $criteria): int
    {
        if ($criteria->matchesNothing()) {
            return 0;
        }
        // Ids and owners only, each re-checked byte for byte, so a folding collation never adds one.
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->filtered($criteria)
            ->select('s.id AS id', 's.ownerScopeId AS owner', ...($this->creatorOnlyEnabled ? WikiQueryRows::CREATOR_FIELDS : []))
            ->getQuery()
            ->getArrayResult();
        $count = 0;
        foreach ($rows as $row) {
            $creatorOnly = in_array($row['creatorOnly'] ?? false, [true, 1, '1'], true);
            if ($this->matches($criteria, WikiQueryRows::string($row['id']), WikiQueryRows::string($row['owner'])) && $this->visible($criteria, $creatorOnly, WikiQueryRows::stringOrNull($row['creatorId'] ?? null))) {
                ++$count;
            }
        }

        return $count;
    }

    public function findSpacesByIds(array $spaceIds): array
    {
        $spaceIds = WikiQueryIds::ids($spaceIds);
        $found    = [];
        foreach (WikiQueryIds::chunks($spaceIds) as $chunk) {
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->live($this->runner->manager()->createQueryBuilder()
                ->select(...$this->fields())
                ->from(WikiSpace::class, 's')
                ->where('s.id IN (:ids)')
                ->setParameter('ids', $chunk))
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $space             = WikiQueryRows::space($row);
                $found[$space->id] = $space;
            }
        }

        $ordered = [];
        foreach ($spaceIds as $id) {
            if (isset($found[$id])) {
                $ordered[$id] = $found[$id];
            }
        }

        return $ordered;
    }

    public function usage(WikiSpaceOwnerScope $ownerScopeType, array $ownerScopeIds): array
    {
        $owners = WikiQueryIds::owners($ownerScopeIds);
        /** @var array<string, array<string, int>> $sums per counter, per exact owner */
        $sums = ['spaces' => [], 'archivedSpaces' => [], 'pages' => [], 'archivedPages' => [], 'bytes' => []];
        foreach (WikiQueryIds::chunks($owners) as $chunk) {
            $manager = $this->runner->manager();
            // Only this chunk's owners: a look-alike row of another chunk's owner is counted by that chunk alone.
            $asked = array_flip($chunk);
            /** @var list<array{owner: mixed, total: mixed, archived: mixed}> $spaces */
            $spaces = $this->owned($manager->createQueryBuilder()->from(WikiSpace::class, 's'), $ownerScopeType, $chunk)
                ->select('s.ownerScopeId AS owner', 'COUNT(s.id) AS total', 'SUM(CASE WHEN s.archivedAt IS NULL THEN 0 ELSE 1 END) AS archived')
                ->getQuery()
                ->getArrayResult();
            /** @var list<array{owner: mixed, total: mixed, archived: mixed}> $pages */
            $pages = $this->owned($manager->createQueryBuilder()->from(WikiPage::class, 'p')->innerJoin('p.space', 's'), $ownerScopeType, $chunk)
                ->select('s.ownerScopeId AS owner', 'COUNT(p.id) AS total', 'SUM(CASE WHEN p.archivedAt IS NULL THEN 0 ELSE 1 END) AS archived')
                ->getQuery()
                ->getArrayResult();
            /** @var list<array{owner: mixed, bytes: mixed}> $bytes */
            $bytes = $this->owned($manager->createQueryBuilder()->from(WikiAttachment::class, 'a')->innerJoin('a.space', 's'), $ownerScopeType, $chunk)
                ->select('s.ownerScopeId AS owner', 'SUM(a.size) AS bytes')
                ->getQuery()
                ->getArrayResult();
            // One group per space (never per owner: a folding collation would merge look-alike owners into one group),
            // summed here per owner read back byte for byte (house rule LQ).
            foreach ($spaces as $row) {
                $owner = WikiQueryRows::string($row['owner']);
                if (isset($asked[$owner])) {
                    $archived                       = WikiQueryRows::int($row['archived']);
                    $sums['spaces'][$owner]         = ($sums['spaces'][$owner] ?? 0) + WikiQueryRows::int($row['total']) - $archived;
                    $sums['archivedSpaces'][$owner] = ($sums['archivedSpaces'][$owner] ?? 0) + $archived;
                }
            }
            foreach ($pages as $row) {
                $owner = WikiQueryRows::string($row['owner']);
                if (isset($asked[$owner])) {
                    $archived                      = WikiQueryRows::int($row['archived']);
                    $sums['pages'][$owner]         = ($sums['pages'][$owner] ?? 0) + WikiQueryRows::int($row['total']) - $archived;
                    $sums['archivedPages'][$owner] = ($sums['archivedPages'][$owner] ?? 0) + $archived;
                }
            }
            foreach ($bytes as $row) {
                $owner = WikiQueryRows::string($row['owner']);
                if (isset($asked[$owner])) {
                    $sums['bytes'][$owner] = ($sums['bytes'][$owner] ?? 0) + WikiQueryRows::int($row['bytes']);
                }
            }
        }

        $usage = [];
        foreach ($owners as $owner) {
            $usage[$owner] = new WikiOwnerUsage(
                $owner,
                $sums['spaces'][$owner] ?? 0,
                $sums['archivedSpaces'][$owner] ?? 0,
                $sums['pages'][$owner] ?? 0,
                $sums['archivedPages'][$owner] ?? 0,
                $sums['bytes'][$owner] ?? 0,
            );
        }

        return $usage;
    }

    /**
     * The spaces query with the criteria's filters (alias `s`), no selection yet.
     */
    private function filtered(WikiSpaceCriteria $criteria): QueryBuilder
    {
        $builder = $this->runner->manager()->createQueryBuilder()->from(WikiSpace::class, 's');
        if ($criteria->ownerScopeType instanceof WikiSpaceOwnerScope) {
            $builder->andWhere('s.ownerScopeType = :type')->setParameter('type', $criteria->ownerScopeType);
        }
        if ($criteria->ownerScopeIds !== null) {
            $builder->andWhere('s.ownerScopeId IN (:owners)')->setParameter('owners', $criteria->ownerScopeIds);
        }
        if ($criteria->spaceIds !== null) {
            $builder->andWhere('s.id IN (:ids)')->setParameter('ids', $criteria->spaceIds);
        }
        // 2.7: the creator-only spaces of anyone but the person (re-checked byte for byte in PHP: a folding collation
        // could match a look-alike creator id).
        if ($this->creatorOnlyEnabled && $criteria->visibleTo instanceof WikiUserRef) {
            $viewerId = $this->creatorOnlyViewer->idOf($criteria->visibleTo);
            if ($viewerId === null) {
                $builder->andWhere('s.creatorOnly = false');
            } else {
                $builder->andWhere('(s.creatorOnly = false OR s.creatorId = :visibleTo)')->setParameter('visibleTo', $viewerId);
            }
        }
        match ($criteria->archived) {
            WikiArchiveFilter::Active   => $builder->andWhere('s.archivedAt IS NULL'),
            WikiArchiveFilter::Archived => $builder->andWhere('s.archivedAt IS NOT NULL'),
            WikiArchiveFilter::Any      => $builder,
        };

        return $this->live($builder);
    }

    /** 2.4: without the spaces in the trash (alias `s`). */
    private function live(QueryBuilder $builder): QueryBuilder
    {
        return $this->trashEnabled ? $builder->andWhere('s.trashedAt IS NULL') : $builder;
    }

    /**
     * Orders the spaces query (alias `s`) by the sort asked.
     */
    private function sorted(QueryBuilder $builder, WikiSpaceSort $sort): QueryBuilder
    {
        [$field, $direction] = match ($sort) {
            WikiSpaceSort::NameAsc     => ['s.name', 'ASC'],
            WikiSpaceSort::NameDesc    => ['s.name', 'DESC'],
            WikiSpaceSort::SlugAsc     => ['s.slug', 'ASC'],
            WikiSpaceSort::CreatedAsc  => ['s.createdAt', 'ASC'],
            WikiSpaceSort::CreatedDesc => ['s.createdAt', 'DESC'],
            WikiSpaceSort::UpdatedDesc => ['s.updatedAt', 'DESC'],
        };

        return $builder->orderBy($field, $direction);
    }

    /**
     * Narrows a query joined to its spaces (alias `s`) to the owners, grouped by space (and its owner id, read back):
     * never by owner id alone, which a folding collation would merge with a look-alike owner's.
     *
     * @param list<string> $owners
     */
    private function owned(QueryBuilder $builder, WikiSpaceOwnerScope $type, array $owners): QueryBuilder
    {
        return $builder->andWhere('s.ownerScopeType = :type')
            ->andWhere('s.ownerScopeId IN (:owners)')
            ->setParameter('type', $type)
            ->setParameter('owners', $owners)
            ->groupBy('s.id')
            ->addGroupBy('s.ownerScopeId');
    }

    /**
     * 2.7: the space columns read, the creator-only ones with the option.
     *
     * @return list<string>
     */
    private function fields(): array
    {
        return $this->creatorOnlyEnabled ? [...WikiQueryRows::SPACE_FIELDS, ...WikiQueryRows::CREATOR_FIELDS] : WikiQueryRows::SPACE_FIELDS;
    }

    /** 2.7: whether the creator-only rule of the criteria lets the row through, byte for byte. */
    private function visible(WikiSpaceCriteria $criteria, bool $creatorOnly, ?string $creatorId): bool
    {
        if (!$creatorOnly || !$criteria->visibleTo instanceof WikiUserRef) {
            return true;
        }
        $viewerId = $this->creatorOnlyViewer->idOf($criteria->visibleTo);

        return $viewerId !== null && $viewerId === $creatorId;
    }

    /** Whether a row read back is exactly one the criteria asked for. */
    private function matches(WikiSpaceCriteria $criteria, string $spaceId, string $ownerScopeId): bool
    {
        return ($criteria->ownerScopeIds === null || in_array($ownerScopeId, $criteria->ownerScopeIds, true))
            && ($criteria->spaceIds === null || in_array($spaceId, $criteria->spaceIds, true));
    }
}
