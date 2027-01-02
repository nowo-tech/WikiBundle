<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageTemplate;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\Uuid;

use function array_chunk;
use function count;
use function is_numeric;
use function is_string;
use function min;
use function usort;

/**
 * 2.19 (WK-TEMPLATES): the rows of `<prefix>_page_templates` ({@see WikiPageTemplate}), through DBAL in the wiki's
 * runner. Every read names the space (`WHERE … AND space_id = ?`) and compares the ids again with `===` (REQ-SEC-006).
 *
 * Concurrency (REQ-RUNTIME-003, docs/CONCURRENCY.md), with no locking read before an insert:
 * - insert(): a plain read of the space's slots and purposes, then an `INSERT` at the lowest free slot. The unique keys
 *   `(space_id, slot)` and `(space_id, purpose)` decide: after a violation the rows are read again, and the answer is
 *   {@see WikiTemplatePurposeTakenException} (the purpose is now taken), {@see WikiTemplateLimitException} (no free
 *   slot) or the next free slot, at most {@see self::MAX_ATTEMPTS} inserts in all; after that the call is a lock
 *   conflict ({@see TransientStorageFailure}, rule 6 `CONFLICT_001`).
 * - update(): one compare-and-set statement on `version`; 0 rows is read again: gone ({@see WikiTemplateNotFoundException})
 *   or changed ({@see WikiTemplateVersionConflictException}); a purpose that hits the unique key is a 409 as well.
 * - delete(): one statement; a row already gone answers false.
 *
 * Stateless (FrankenPHP worker mode).
 *
 * @internal
 */
final readonly class DoctrineWikiTemplateStore
{
    /** Inserts tried at most by one insert() (the first one included). */
    public const MAX_ATTEMPTS = 3;

    /** The largest slot a SMALLINT column holds. */
    public const MAX_SLOT = 32767;

    /** Rows updated per statement by the erasure. */
    private const CHUNK = 500;

    /** The columns every read returns. */
    private const COLUMNS = ['id', 'space_id', 'slot', 'purpose', 'title', 'icon', 'body_markdown', 'created_by', 'created_at', 'updated_at', 'version'];

    /**
     * @param bool $onlyIfTableExists audit ZWC-3: true with `templates.enabled: false`: the erasure and the export
     *                                still cover the table while it exists (it stays in the schema), and do nothing
     *                                without it
     */
    public function __construct(private WikiTransactionRunner $runner, private bool $onlyIfTableExists = false)
    {
    }

    /**
     * The space's templates, by title then id (the body included).
     *
     * @return list<WikiTemplateRow>
     */
    public function all(string $spaceId): array
    {
        $rows = [];
        foreach ($this->select()->where('space_id = :space')->setParameter('space', $spaceId)->executeQuery()->fetchAllAssociative() as $row) {
            if ($row['space_id'] === $spaceId) {
                $rows[] = WikiTemplateRow::fromRow($row);
            }
        }
        usort($rows, static fn (WikiTemplateRow $a, WikiTemplateRow $b): int => [$a->title, $a->id] <=> [$b->title, $b->id]);

        return $rows;
    }

    /** The space's template with exactly that id, or null. */
    public function find(string $spaceId, string $templateId): ?WikiTemplateRow
    {
        $found = $this->select()
            ->where('id = :id')
            ->andWhere('space_id = :space')
            ->setParameter('id', $templateId)
            ->setParameter('space', $spaceId)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($found as $row) {
            if ($row['id'] === $templateId && $row['space_id'] === $spaceId) {
                return WikiTemplateRow::fromRow($row);
            }
        }

        return null;
    }

    /** The space's template with exactly that purpose, or null. */
    public function findByPurpose(string $spaceId, string $purpose): ?WikiTemplateRow
    {
        $found = $this->select()
            ->where('space_id = :space')
            ->andWhere('purpose = :purpose')
            ->setParameter('space', $spaceId)
            ->setParameter('purpose', $purpose)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($found as $row) {
            if ($row['space_id'] === $spaceId && $row['purpose'] === $purpose) {
                return WikiTemplateRow::fromRow($row);
            }
        }

        return null;
    }

    /**
     * Writes a new template at the lowest free slot of `1..$limit`.
     *
     * @param string|null $createdBy the creator's user id (the `created_by` column), or null
     *
     * @throws WikiTemplateLimitException when every slot is taken
     * @throws WikiTemplatePurposeTakenException when another template of the space has the purpose
     * @throws TransientStorageFailure after {@see self::MAX_ATTEMPTS} lost races (a lock conflict)
     */
    public function insert(string $spaceId, WikiTemplateInput $in, ?string $createdBy, int $limit): WikiTemplateRow
    {
        $limit      = min($limit, self::MAX_SLOT);
        $connection = $this->connection();
        $table      = $this->table();
        for ($attempt = 1;; ++$attempt) {
            // A plain read (no lock) of the space's slots and purposes.
            /** @var list<array{space_id: string, slot: int|string|null, purpose: string|null}> $rows */
            $rows = $connection->createQueryBuilder()
                ->select('space_id', 'slot', 'purpose')
                ->from($table)
                ->where('space_id = :space')
                ->setParameter('space', $spaceId)
                ->executeQuery()
                ->fetchAllAssociative();
            $taken = [];
            $own   = 0;
            foreach ($rows as $row) {
                if (is_numeric($row['slot'])) {
                    $taken[(int) $row['slot']] = true;
                }
                // Exact ids only (REQ-SEC-006): a look-alike space's rows count for the slots, never as the space's own.
                if ($row['space_id'] === $spaceId) {
                    ++$own;
                    if ($in->purpose !== null && $row['purpose'] === $in->purpose) {
                        throw new WikiTemplatePurposeTakenException();
                    }
                }
            }
            $slot = 1;
            while (isset($taken[$slot])) {
                ++$slot;
            }
            // A look-alike space's rows (a folding collation) keep their slots; the range grows by them (bounded by SMALLINT).
            if ($own >= $limit || $slot > min(self::MAX_SLOT, $limit + count($rows) - $own)) {
                throw new WikiTemplateLimitException($limit);
            }
            if ($attempt > self::MAX_ATTEMPTS) {
                throw new TransientStorageFailure(1);
            }
            $now = new DateTimeImmutable();
            $id  = Uuid::generate()->toString();
            try {
                // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
                $this->runner->runOnConnection(static fn (): int => (int) $connection->insert($table, [
                    'id'            => $id,
                    'space_id'      => $spaceId,
                    'slot'          => $slot,
                    'purpose'       => $in->purpose,
                    'title'         => $in->title,
                    'icon'          => $in->icon,
                    'body_markdown' => $in->bodyMarkdown,
                    'created_by'    => $createdBy,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                    'version'       => 1,
                ], ['slot' => Types::SMALLINT, 'created_at' => Types::DATETIME_IMMUTABLE, 'updated_at' => Types::DATETIME_IMMUTABLE, 'version' => Types::INTEGER]));

                return new WikiTemplateRow($id, $spaceId, $slot, $in->purpose, $in->title, $in->icon, $in->bodyMarkdown, $createdBy, $now, $now, 1);
            } catch (UniqueConstraintViolationException) {
                // A concurrent request took the slot or the purpose: read again.
            }
        }
    }

    /**
     * Rewrites a template if its version is still `$expectedVersion` (one statement).
     *
     * @throws WikiTemplateNotFoundException when the row is gone
     * @throws WikiTemplateVersionConflictException when the version changed
     * @throws WikiTemplatePurposeTakenException when another template of the space has the new purpose
     */
    public function update(string $spaceId, string $templateId, WikiTemplateInput $in, int $expectedVersion): WikiTemplateRow
    {
        $connection = $this->connection();
        $table      = $this->table();
        $now        = new DateTimeImmutable();
        try {
            // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
            $changed = (int) $this->runner->runOnConnection(static fn (): int => (int) $connection->executeStatement(
                'UPDATE ' . $table . ' SET title = ?, icon = ?, body_markdown = ?, purpose = ?, updated_at = ?, version = version + 1 WHERE id = ? AND space_id = ? AND version = ?',
                [$in->title, $in->icon, $in->bodyMarkdown, $in->purpose, $now, $templateId, $spaceId, $expectedVersion],
                [Types::STRING, Types::STRING, Types::TEXT, Types::STRING, Types::DATETIME_IMMUTABLE, Types::STRING, Types::STRING, Types::INTEGER],
            ));
        } catch (UniqueConstraintViolationException) {
            throw new WikiTemplatePurposeTakenException();
        }
        $row = $this->find($spaceId, $templateId);
        if (!$row instanceof WikiTemplateRow) {
            throw new WikiTemplateNotFoundException();
        }
        if ($changed === 0) {
            throw new WikiTemplateVersionConflictException($row->version);
        }

        return $row;
    }

    /** Deletes a template (one statement); false when it was already gone. */
    public function delete(string $spaceId, string $templateId): bool
    {
        $connection = $this->connection();
        $table      = $this->table();

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(static fn (): int => (int) $connection->executeStatement(
            'DELETE FROM ' . $table . ' WHERE id = ? AND space_id = ?',
            [$templateId, $spaceId],
        )) > 0;
    }

    /**
     * The templates a person created (the privacy export): id, space id and title.
     *
     * @return list<array{id: string, space_id: string, title: string}>
     */
    public function createdBy(string $userId): array
    {
        if (!$this->tableIsThere()) {
            return [];
        }
        $out = [];
        foreach ($this->createdRows($userId) as $row) {
            $out[] = ['id' => $row['id'], 'space_id' => $row['space_id'], 'title' => $row['title']];
        }

        return $out;
    }

    /**
     * The person's erasure: `created_by` set to NULL on the templates they created (by primary key, exact ids only).
     *
     * @return int the rows changed
     */
    public function forgetCreator(string $userId): int
    {
        if (!$this->tableIsThere()) {
            return 0;
        }
        $ids = [];
        foreach ($this->createdRows($userId) as $row) {
            $ids[] = $row['id'];
        }
        if ($ids === []) {
            return 0;
        }
        $connection = $this->connection();
        $table      = $this->table();

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return (int) $this->runner->runOnConnection(static function () use ($connection, $table, $ids): int {
            $changed = 0;
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $changed += (int) $connection->executeStatement('UPDATE ' . $table . ' SET created_by = NULL WHERE id IN (?)', [$chunk], [ArrayParameterType::STRING]);
            }

            return $changed;
        });
    }

    /** The table's name (`<prefix>_page_templates`). */
    /**
     * Audit ZWC-7: the slugs of the space's pages that are `$base` or start with `$base-`, in one read (archived pages
     * included: their slugs are taken too). Matched exactly in PHP (a folding collation never answers for another slug).
     *
     * @return array<string, true>
     */
    public function takenSlugs(string $spaceId, string $base): array
    {
        $manager  = $this->runner->manager();
        $metadata = $manager->getClassMetadata(WikiPage::class);
        $slug     = $metadata->getColumnName('slug');
        $space    = $metadata->getSingleAssociationJoinColumnName('space');
        /** @var list<array{slug: mixed, space_id: mixed}> $rows */
        $rows = $this->connection()->createQueryBuilder()
            ->select('p.' . $slug . ' AS slug', 'p.' . $space . ' AS space_id')
            ->from($metadata->getTableName(), 'p')
            ->where('p.' . $space . ' = :space')
            ->andWhere('p.' . $slug . ' = :base OR p.' . $slug . ' LIKE :prefix')
            ->setParameter('space', $spaceId)
            ->setParameter('base', $base)
            ->setParameter('prefix', $base . '-%')
            ->executeQuery()
            ->fetchAllAssociative();
        $taken = [];
        foreach ($rows as $row) {
            if ((string) $row['space_id'] === $spaceId && is_string($row['slug'])) {
                $taken[$row['slug']] = true;
            }
        }

        return $taken;
    }

    /**
     * Whether the table is there to read: always with `templates.enabled`; with the feature off, whether it exists (a
     * database that cannot be asked fails the erasure loudly rather than skip rows).
     */
    public function tableIsThere(): bool
    {
        return !$this->onlyIfTableExists || $this->connection()->createSchemaManager()->tablesExist([$this->table()]);
    }

    public function table(): string
    {
        return $this->runner->manager()->getClassMetadata(WikiPageTemplate::class)->getTableName();
    }

    /**
     * @return list<array{id: string, space_id: string, title: string}>
     */
    private function createdRows(string $userId): array
    {
        /** @var list<array{id: string, space_id: string, title: string, created_by: mixed}> $rows */
        $rows = $this->connection()->createQueryBuilder()
            ->select('id', 'space_id', 'title', 'created_by')
            ->from($this->table())
            ->where('created_by = :user')
            ->orderBy('id')
            ->setParameter('user', $userId)
            ->executeQuery()
            ->fetchAllAssociative();
        $out = [];
        foreach ($rows as $row) {
            // Exact ids only (REQ-SEC-006): an integer user id comes back as an integer or a string.
            if ((is_string($row['created_by']) || is_numeric($row['created_by'])) && (string) $row['created_by'] === $userId) {
                $out[] = ['id' => $row['id'], 'space_id' => $row['space_id'], 'title' => $row['title']];
            }
        }

        return $out;
    }

    private function select(): QueryBuilder
    {
        return $this->connection()->createQueryBuilder()->select(...self::COLUMNS)->from($this->table());
    }

    private function connection(): Connection
    {
        return $this->runner->manager()->getConnection();
    }
}
