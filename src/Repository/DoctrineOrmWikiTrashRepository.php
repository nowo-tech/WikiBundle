<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\WikiBundle\Doctrine\WikiEntityManagerProvider;
use Nowo\WikiBundle\Doctrine\WikiFlusher;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageLink;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Transaction\WikiFlushObserver;
use SortDirection;
use Throwable;

use function array_chunk;
use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function is_object;
use function spl_object_id;

/**
 * Doctrine trash store (1.14, T065): the `<prefix>_page_trash` table, part of the schema only with `trash.enabled`.
 * 2.4: also the reads of the space trash (the trash columns of the spaces table) — {@see WikiTrashBatchReaderInterface}.
 */
final readonly class DoctrineOrmWikiTrashRepository implements WikiTrashRepositoryInterface, WikiTrashBatchReaderInterface
{
    /**
     * @param WikiCommentRepositoryInterface|null $comments 1.16: the comment store (with comments.enabled), whose rows
     *                                                      of purged pages are deleted explicitly (no reliance on FKs)
     */
    public function __construct(
        private EntityManagerInterface|WikiEntityManagerProvider $entityManager,
        private ?WikiCommentRepositoryInterface $comments = null,
    ) {
    }

    public function saveBatch(array $entries): void
    {
        $entityManager = $this->entityManager();
        foreach ($entries as $entry) {
            $entityManager->persist($entry);
        }
        WikiFlusher::flush($entityManager);
    }

    public function findRoots(WikiSpace $space): array
    {
        /* @var list<WikiTrashEntry> */
        return $this->entityManager()->createQueryBuilder()
            ->select('t', 'p')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->where('p.space = :space')
            ->andWhere('t.root = true')
            ->setParameter('space', $space)
            ->orderBy('t.deletedAt', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    public function findBatch(WikiSpace $space, string $batchId): array
    {
        /* @var list<WikiTrashEntry> */
        return $this->entityManager()->createQueryBuilder()
            ->select('t', 'p')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->where('p.space = :space')
            ->andWhere('t.batchId = :batch')
            ->setParameter('space', $space)
            ->setParameter('batch', $batchId)
            ->orderBy('t.root', SortDirection::Descending)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function trashedPageIds(WikiSpace $space): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager()->createQueryBuilder()
            ->select('IDENTITY(t.page)')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->where('p.space = :space')
            ->setParameter('space', $space)
            ->getQuery()
            ->getSingleColumnResult();

        return array_fill_keys($ids, true);
    }

    public function findExpiredBatches(DateTimeImmutable $before, int $limit = 100, int $offset = 0): array
    {
        /** @var list<WikiTrashEntry> $roots */
        $roots = $this->entityManager()->createQueryBuilder()
            ->select('t', 'p', 's')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->join('p.space', 's')
            ->where('t.root = true')
            ->andWhere('t.deletedAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->orderBy('t.deletedAt', SortDirection::Ascending)
            ->addOrderBy('t.batchId', SortDirection::Ascending)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(static fn (WikiTrashEntry $root): array => ['batch' => $root->getBatchId(), 'space' => $root->getPage()->getSpace()], $roots);
    }

    public function removeBatch(string $batchId): void
    {
        $entityManager = $this->entityManager();
        $entityManager->createQueryBuilder()->delete(WikiTrashEntry::class, 't')
            ->where('t.batchId = :batch')->setParameter('batch', $batchId)
            ->getQuery()->execute();
        // 1.40.2 (REQ-RUNTIME-002): the DQL delete left the entries of the batch managed; a manager kept across
        // requests (no services resetter) would carry them forever.
        foreach ($entityManager->getUnitOfWork()->getIdentityMap()[WikiTrashEntry::class] ?? [] as $entry) {
            if ($entry instanceof WikiTrashEntry && $entry->getBatchId() === $batchId) {
                $entityManager->detach($entry);
            }
        }
        WikiFlusher::flush($entityManager);
    }

    public function deletePages(array $pages): void
    {
        if ($pages === []) {
            return;
        }
        $entityManager = $this->entityManager();
        $ids           = array_values(array_map(static fn (WikiPage $page): string => $page->getId(), $pages));
        $entityManager->beginTransaction();
        try {
            $entityManager->createQueryBuilder()->update(WikiPage::class, 'p')->set('p.currentRevision', ':none')
                ->where('p.id IN (:ids)')->setParameter('none', null)->setParameter('ids', $ids)->getQuery()->execute();
            // Pages under a purged page that are not purged with it (e.g. restored meanwhile) move to the top level.
            $entityManager->createQueryBuilder()->update(WikiPage::class, 'p')->set('p.parent', ':none')
                ->where('p.parent IN (:ids)')->andWhere('p.id NOT IN (:ids)')->setParameter('none', null)->setParameter('ids', $ids)->getQuery()->execute();
            // 1.16 (audit EI-L5): comments go with their pages even where foreign keys are not enforced (SQLite).
            $this->comments?->deleteForPages($ids);
            foreach ([WikiPageRevision::class, WikiPageLink::class, WikiTrashEntry::class] as $class) {
                $entityManager->createQueryBuilder()->delete($class, 'x')->where('x.page IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
            }
            // Children first (a parent pointer inside the batch would block the delete on strict platforms).
            $entityManager->createQueryBuilder()->update(WikiPage::class, 'p')->set('p.parent', ':none')
                ->where('p.id IN (:ids)')->setParameter('none', null)->setParameter('ids', $ids)->getQuery()->execute();
            $entityManager->createQueryBuilder()->delete(WikiPage::class, 'p')->where('p.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
            $entityManager->commit();
        } catch (Throwable $exception) {
            WikiFlusher::abandon($entityManager);

            throw $exception;
        }
        $this->forgetPurged($entityManager, $ids);
    }

    /**
     * 1.40.2 (REQ-RUNTIME-002): after the DQL deletes, the manager forgets every wiki row they removed, not only the
     * purged pages. Up to 1.40.1 the trash entries, revisions, links and comments of the purged pages stayed managed
     * and pointing at detached pages, and the sub-pages left in place kept their old parent: the next flush on that
     * manager (the next wiki write in the same request or command, or of a worker whose manager is never cleared)
     * failed with "new entity found through WikiTrashEntry#page". A wiki row that points at a forgotten one is
     * forgotten too (comment → thread → page, label → revision → page). A page that survives the purge gets its pointer
     * to a purged page set to null in memory and in the unit of work's original data, as the DQL did in the database
     * (1.40.2, audit SH-I1: not read again, which dropped that page's other pending changes). The application's
     * entities are left as they are.
     *
     * @param list<string> $ids the purged page ids
     */
    private function forgetPurged(EntityManagerInterface $entityManager, array $ids): void
    {
        $purged     = array_fill_keys($ids, true);
        $unitOfWork = $entityManager->getUnitOfWork();
        $gone       = [];
        // Surviving pages: object id => [page, metadata, fields that point at a forgotten row].
        $unlink = [];
        do {
            $more = false;
            foreach ($unitOfWork->getIdentityMap() as $class => $entities) {
                if (!WikiFlushObserver::isWikiEntity($class)) {
                    continue;
                }
                $metadata = $entityManager->getClassMetadata($class);
                foreach ($entities as $entity) {
                    $oid = spl_object_id($entity);
                    if (isset($gone[$oid]) || isset($unlink[$oid])) {
                        continue;
                    }
                    if ($entity instanceof WikiPage && isset($purged[$entity->getId()])) {
                        $gone[$oid] = $entity;
                        $more       = true;

                        continue;
                    }
                    $fields = [];
                    foreach ($metadata->associationMappings as $field => $mapping) {
                        $target = $mapping->isToOne() ? $metadata->getFieldValue($entity, $field) : null;
                        if (is_object($target) && (isset($gone[spl_object_id($target)]) || ($target instanceof WikiPage && isset($purged[$target->getId()])))) {
                            $fields[] = $field;
                        }
                    }
                    if ($fields === []) {
                        continue;
                    }
                    if ($entity instanceof WikiPage) {
                        $unlink[$oid] = [$entity, $metadata, $fields];
                    } else {
                        $gone[$oid] = $entity;
                        $more       = true;
                    }
                }
            }
        } while ($more);
        foreach ($gone as $entity) {
            $entityManager->detach($entity);
        }
        foreach ($unlink as $oid => [$page, $metadata, $fields]) {
            foreach ($fields as $field) {
                $metadata->setFieldValue($page, $field, null);
                $unitOfWork->setOriginalEntityProperty($oid, $field, null);
            }
        }
    }

    public function expiredRoots(DateTimeImmutable $before, int $limit, int $offset = 0): array
    {
        /* @var list<WikiTrashEntry> */
        return $this->entityManager()->createQueryBuilder()
            ->select('t', 'p', 's')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->join('p.space', 's')
            ->where('t.root = true')
            ->andWhere('t.deletedAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->orderBy('t.deletedAt', SortDirection::Ascending)
            ->addOrderBy('t.batchId', SortDirection::Ascending)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function trashedSpacesBefore(DateTimeImmutable $before, int $limit, int $offset = 0): array
    {
        /* @var list<WikiSpace> */
        return $this->entityManager()->createQueryBuilder()
            ->select('s')
            ->from(WikiSpace::class, 's')
            ->where('s.trashedAt IS NOT NULL')
            ->andWhere('s.trashedAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->orderBy('s.trashedAt', SortDirection::Ascending)
            ->addOrderBy('s.id', SortDirection::Ascending)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function rootsOf(array $spaceIds, int $limit): array
    {
        if ($spaceIds === []) {
            return [];
        }

        /** @var list<WikiTrashEntry> $roots */
        $roots = $this->entityManager()->createQueryBuilder()
            ->select('t', 'p', 's')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->join('p.space', 's')
            ->where('t.root = true')
            ->andWhere('s.id IN (:spaces)')
            ->andWhere('s.trashedAt IS NULL')
            ->setParameter('spaces', array_values(array_unique($spaceIds)))
            ->orderBy('t.deletedAt', SortDirection::Descending)
            ->addOrderBy('t.batchId', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        // House rule LQ: only the exact space ids count (a folding collation may also match a look-alike one).
        return array_values(array_filter($roots, static fn (WikiTrashEntry $root): bool => in_array($root->getPage()->getSpace()->getId(), $spaceIds, true)));
    }

    public function trashedSpacesOf(array $spaceIds, int $limit): array
    {
        if ($spaceIds === []) {
            return [];
        }

        /** @var list<WikiSpace> $spaces */
        $spaces = $this->entityManager()->createQueryBuilder()
            ->select('s')
            ->from(WikiSpace::class, 's')
            ->where('s.id IN (:spaces)')
            ->andWhere('s.trashedAt IS NOT NULL')
            ->setParameter('spaces', array_values(array_unique($spaceIds)))
            ->orderBy('s.trashedAt', SortDirection::Descending)
            ->addOrderBy('s.id', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_values(array_filter($spaces, static fn (WikiSpace $space): bool => in_array($space->getId(), $spaceIds, true)));
    }

    public function batchSizes(array $batchIds): array
    {
        if ($batchIds === []) {
            return [];
        }

        /** @var list<array{batch: string, pages: int|string}> $rows */
        $rows = $this->entityManager()->createQueryBuilder()
            ->select('t.batchId AS batch', 'COUNT(t.id) AS pages')
            ->from(WikiTrashEntry::class, 't')
            ->where('t.batchId IN (:batches)')
            ->setParameter('batches', array_values(array_unique($batchIds)))
            ->groupBy('t.batchId')
            ->getQuery()
            ->getArrayResult();
        $sizes = [];
        foreach ($rows as $row) {
            $sizes[$row['batch']] = (int) $row['pages'];
        }

        return $sizes;
    }

    public function trashedAmong(array $pageIds): array
    {
        $trashed = [];
        foreach (array_chunk(array_values(array_unique($pageIds)), DoctrineOrmWikiSpaceRepository::FIND_BY_IDS_CHUNK) as $chunk) {
            /** @var list<string> $inTrash */
            $inTrash = $this->entityManager()->createQueryBuilder()
                ->select('IDENTITY(t.page)')
                ->from(WikiTrashEntry::class, 't')
                ->where('t.page IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getSingleColumnResult();
            /** @var list<string> $inTrashedSpace */
            $inTrashedSpace = $this->entityManager()->createQueryBuilder()
                ->select('p.id')
                ->from(WikiPage::class, 'p')
                ->join('p.space', 's')
                ->where('p.id IN (:ids)')
                ->andWhere('s.trashedAt IS NOT NULL')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getSingleColumnResult();
            foreach ([...$inTrash, ...$inTrashedSpace] as $id) {
                if (in_array($id, $chunk, true)) {
                    $trashed[$id] = true;
                }
            }
        }

        return $trashed;
    }

    public function trashedBy(string $userId): array
    {
        $rows = [];
        /** @var list<WikiTrashEntry> $roots */
        $roots = $this->entityManager()->createQueryBuilder()
            ->select('t', 'p')
            ->from(WikiTrashEntry::class, 't')
            ->join('t.page', 'p')
            ->where('t.deletedBy = :user')
            ->andWhere('t.root = true')
            ->setParameter('user', $userId)
            ->orderBy('t.deletedAt', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
        foreach ($roots as $root) {
            // House rule LQ: the person's own rows only, byte for byte.
            if ($root->getDeletedBy() === $userId) {
                $rows[] = ['kind' => 'page', 'batch_id' => $root->getBatchId(), 'space_id' => $root->getPage()->getSpace()->getId(), 'page_id' => $root->getPage()->getId(), 'trashed_at' => $root->getDeletedAt()];
            }
        }
        foreach ($this->spacesTrashedBy($userId) as $space) {
            $rows[] = ['kind' => 'space', 'batch_id' => (string) $space->getTrashBatchId(), 'space_id' => $space->getId(), 'page_id' => null, 'trashed_at' => $space->getTrashedAt() ?? $space->getUpdatedAt()];
        }

        return $rows;
    }

    public function eraseTrashedBy(string $userId): int
    {
        $entityManager = $this->entityManager();
        /** @var list<WikiTrashEntry> $entries */
        $entries = $entityManager->createQueryBuilder()
            ->select('t')
            ->from(WikiTrashEntry::class, 't')
            ->where('t.deletedBy = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getResult();
        $entryIds = array_values(array_map(static fn (WikiTrashEntry $entry): string => $entry->getId(), array_filter($entries, static fn (WikiTrashEntry $entry): bool => $entry->getDeletedBy() === $userId)));
        $spaceIds = array_values(array_map(static fn (WikiSpace $space): string => $space->getId(), $this->spacesTrashedBy($userId)));
        $changed  = 0;
        foreach (array_chunk($entryIds, DoctrineOrmWikiSpaceRepository::FIND_BY_IDS_CHUNK) as $chunk) {
            $changed += (int) $entityManager->createQueryBuilder()->update(WikiTrashEntry::class, 't')->set('t.deletedBy', ':none')
                ->where('t.id IN (:ids)')->setParameter('none', null)->setParameter('ids', $chunk)->getQuery()->execute();
        }
        foreach (array_chunk($spaceIds, DoctrineOrmWikiSpaceRepository::FIND_BY_IDS_CHUNK) as $chunk) {
            $changed += (int) $entityManager->createQueryBuilder()->update(WikiSpace::class, 's')->set('s.trashedBy', ':none')
                ->where('s.id IN (:ids)')->setParameter('none', null)->setParameter('ids', $chunk)->getQuery()->execute();
        }
        // The DQL updates bypass the identity map: rows the manager holds are read again (no stale actor kept).
        foreach ([...$entries, ...$this->heldSpaces($spaceIds)] as $held) {
            if ($entityManager->contains($held)) {
                $entityManager->refresh($held);
            }
        }

        return $changed;
    }

    /**
     * Spaces whose trash actor is exactly the person.
     *
     * @return list<WikiSpace>
     */
    private function spacesTrashedBy(string $userId): array
    {
        /** @var list<WikiSpace> $spaces */
        $spaces = $this->entityManager()->createQueryBuilder()
            ->select('s')
            ->from(WikiSpace::class, 's')
            ->where('s.trashedBy = :user')
            ->setParameter('user', $userId)
            ->orderBy('s.trashedAt', SortDirection::Ascending)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_values(array_filter($spaces, static fn (WikiSpace $space): bool => $space->getTrashedBy() === $userId));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<WikiSpace>
     */
    private function heldSpaces(array $ids): array
    {
        $held = [];
        foreach ($ids as $id) {
            $space = $this->entityManager()->getUnitOfWork()->tryGetById($id, WikiSpace::class);
            if ($space instanceof WikiSpace) {
                $held[] = $space;
            }
        }

        return $held;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->entityManager instanceof WikiEntityManagerProvider ? $this->entityManager->get() : $this->entityManager;
    }
}
