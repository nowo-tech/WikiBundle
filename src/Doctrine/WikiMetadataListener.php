<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\WikiBundle\Doctrine\Type\WikiUserRefType;
use Nowo\WikiBundle\Entity\WikiApiIdempotencyRecord;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiCollabDocument;
use Nowo\WikiBundle\Entity\WikiCollabUpdate;
use Nowo\WikiBundle\Entity\WikiComment;
use Nowo\WikiBundle\Entity\WikiCommentReaction;
use Nowo\WikiBundle\Entity\WikiCommentThread;
use Nowo\WikiBundle\Entity\WikiImportRef;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Entity\WikiPageLink;
use Nowo\WikiBundle\Entity\WikiPageReference;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiPageTemplate;
use Nowo\WikiBundle\Entity\WikiPageVisit;
use Nowo\WikiBundle\Entity\WikiRevisionLabel;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;
use Throwable;

use function array_replace_recursive;
use function array_reverse;
use function array_values;
use function ltrim;
use function sha1;
use function substr;

/**
 * Applies configurable table names and user entity mapping to wiki entities.
 */
final readonly class WikiMetadataListener
{
    /** `database.user_reference: entity` (default): the user fields are `ManyToOne` relations to `user_class`. */
    public const USER_REFERENCE_ENTITY = 'entity';

    /** `database.user_reference: id` (1.36): the user fields are string id columns ({@see WikiUserRefType}). */
    public const USER_REFERENCE_ID = 'id';

    /**
     * Stores the configured table names and the application user class.
     *
     * @param string $spacesTableName table name for wiki spaces
     * @param string $pagesTableName table name for wiki pages
     * @param string $revisionsTableName table name for wiki page revisions
     * @param string $userClass entity class targeted by the revision author association
     * @param string $linksTableName table name for page links (1.9)
     * @param string $attachmentsTableName table name for attachments (1.9)
     * @param string $collabDocumentsTableName table name for collaboration documents (1.13)
     * @param string $collabUpdatesTableName table name for the collaboration Yjs log (1.13)
     * @param bool $collaborationEnabled false: the two collaboration tables are left out of the generated schema (1.13.1)
     * @param string $trashTableName table name for the trash (1.14)
     * @param bool $trashEnabled false: the trash table is left out of the generated schema (1.14), and (2.4) the space
     *                           trash columns of the spaces table are not mapped
     * @param string $revisionLabelsTableName table name for the named versions (1.15)
     * @param bool $historyTimeline false: the named-version table is left out of the generated schema (1.15)
     * @param string $commentTablePrefix prefix of the three comment tables `<prefix>_comment_threads`, `_comments`,
     *                                   `_comment_reactions` (1.16)
     * @param bool $commentsEnabled false: the comment tables are left out of the generated schema (1.16)
     * @param string $apiIdempotencyTableName table name for the REST API's idempotency store (1.24)
     * @param bool $apiIdempotencyEnabled true only with `api.enabled` and the bundle's own store (1.24)
     * @param string $userReference `database.user_reference` (1.36): `entity` maps the user fields as relations to
     *                              `$userClass`, `id` as string id columns ({@see WikiUserRefType})
     * @param string $quickAccessTablePrefix 1.45: prefix of `<prefix>_page_favourites`, `_page_visits` and `_page_references`
     * @param bool $favouritesEnabled 1.45: false leaves the favourites table out of the generated schema
     * @param bool $recentsEnabled 1.45: false leaves the visits table out of the generated schema
     * @param bool $backlinksEnabled 1.45: false leaves the reference index table out of the generated schema
     * @param bool $publishedSpacesEnabled 2.3: false leaves the publication columns (`published_at` of spaces and pages,
     *                                     `publish_version` of pages) unmapped, so they are not part of the schema
     * @param bool $creatorOnlyEnabled 2.7: false leaves the creator-only columns (`creator_id`, `creator_only` of spaces)
     *                                 unmapped, so they are not part of the schema
     * @param string $importRefsTableName 2.15: table name for the import port's mappings
     * @param bool $importApiEnabled 2.15: false leaves the import mapping table out of the generated schema
     * @param bool $favouritesHostStore 2.18: `favourites.store` names a host store (`$favouritesEnabled` is then false):
     *                                  an existing favourites table stays in the generated schema (audit ZVV-L1)
     * @param string $templatesTableName 2.19: table name for the space templates (`<prefix>_page_templates`)
     * @param bool $templatesEnabled 2.19: false leaves the templates table out of the generated schema
     */
    public function __construct(
        private string $spacesTableName,
        private string $pagesTableName,
        private string $revisionsTableName,
        private string $userClass,
        private string $linksTableName = 'wiki_page_links',
        private string $attachmentsTableName = 'wiki_attachments',
        private string $collabDocumentsTableName = 'wiki_page_collab_documents',
        private string $collabUpdatesTableName = 'wiki_page_collab_updates',
        private bool $collaborationEnabled = true,
        private string $trashTableName = 'wiki_page_trash',
        private bool $trashEnabled = true,
        private string $revisionLabelsTableName = 'wiki_revision_labels',
        private bool $historyTimeline = true,
        private string $commentTablePrefix = 'wiki',
        private bool $commentsEnabled = true,
        private string $apiIdempotencyTableName = 'wiki_api_idempotency',
        private bool $apiIdempotencyEnabled = false,
        private string $userReference = self::USER_REFERENCE_ENTITY,
        private string $quickAccessTablePrefix = 'wiki',
        private bool $favouritesEnabled = false,
        private bool $recentsEnabled = false,
        private bool $backlinksEnabled = false,
        private bool $publishedSpacesEnabled = false,
        private bool $creatorOnlyEnabled = false,
        private string $importRefsTableName = 'wiki_import_refs',
        private bool $importApiEnabled = false,
        private bool $favouritesHostStore = false,
        private string $templatesTableName = 'wiki_page_templates',
        private bool $templatesEnabled = false,
    ) {
    }

    /**
     * Without the trash (`trash.enabled: false`, 1.14) its table is not part of the schema either. Without co-editing
     * (`collaboration.enabled: false`) the collaboration tables are not part of the schema, so
     * `doctrine:schema:update` and `doctrine:migrations:diff` do not ask for them (1.13.1). The entities stay mapped (no
     * service uses them then); a host enabling co-editing later gets the two tables in its next diff.
     */
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        // Only the wiki's entity manager (where the wiki entities are mapped), only the tables of disabled features.
        if ($args->getEntityManager()->getMetadataFactory()->isTransient(WikiCollabDocument::class)) {
            return;
        }
        $tables = $this->collaborationEnabled ? [] : [$this->collabUpdatesTableName, $this->collabDocumentsTableName];
        if (!$this->trashEnabled) {
            $tables[] = $this->trashTableName;
        }
        if (!$this->historyTimeline) {
            $tables[] = $this->revisionLabelsTableName;
        }
        // 1.24 (spec 218): only with api.enabled and the bundle's own idempotency store.
        if (!$this->apiIdempotencyEnabled) {
            $tables[] = $this->apiIdempotencyTableName;
        }
        // 1.45: favourites, recents and the backlink index, each only when it is on. 2.18 (audit ZVV-L1): with a host
        // favourite store an existing favourites table stays in the schema (as the import mappings, ZQS-L3), so a schema
        // diff never drops the rows not copied yet to the host's store; drop it by hand once they are (UPGRADING).
        foreach ($this->quickAccessTables() as $class => $table) {
            if (!match ($class) {
                WikiPageFavourite::class => $this->favouritesEnabled || ($this->favouritesHostStore && $this->tableExists($args->getEntityManager(), $table)),
                WikiPageVisit::class     => $this->recentsEnabled,
                default                  => $this->backlinksEnabled,
            }) {
                $tables[] = $table;
            }
        }
        // 2.15: the import port's mappings, only with import_api.enabled. Audit ZQS-L3: once the table exists it stays in
        // the schema with the option off, so a schema diff never drops the mappings (a later import would then create
        // every page again); drop it by hand once you will never import again (UPGRADING).
        if (!$this->importApiEnabled && !$this->tableExists($args->getEntityManager(), $this->importRefsTableName)) {
            $tables[] = $this->importRefsTableName;
        }
        // 2.19: the space templates, only with templates.enabled. Audit ZWC-3: once the table exists it stays in the
        // schema with the option off (as the import mappings), so a schema diff never drops the templates; drop it by
        // hand once you will never use templates again (UPGRADING).
        if (!$this->templatesEnabled && !$this->tableExists($args->getEntityManager(), $this->templatesTableName)) {
            $tables[] = $this->templatesTableName;
        }
        if (!$this->commentsEnabled) {
            // Children first: a platform that drops foreign keys with the table never sees a dangling one.
            $tables = [...$tables, ...array_reverse(array_values($this->commentTables()))];
        }
        $schema = $args->getSchema();
        foreach ($tables as $table) {
            if ($schema->hasTable($table)) {
                $schema->dropTable($table);
            }
        }
    }

    /**
     * Whether the table exists in the database (audit ZQS-L3). When the database cannot be asked, it is taken as
     * existing: keeping a table in the generated schema loses nothing, dropping one may.
     */
    private function tableExists(EntityManagerInterface $manager, string $table): bool
    {
        try {
            return $manager->getConnection()->createSchemaManager()->tablesExist([$table]);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Applies the configured table names to the wiki entities and remaps the revision author to the user class.
     *
     * @param LoadClassMetadataEventArgs $args Doctrine metadata event arguments
     */
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $metadata = $args->getClassMetadata();
        $class    = $metadata->getName();

        if ($class === WikiSpace::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->spacesTableName]));
            $this->unmapPublication($metadata, ['publishedAt']);
            // 2.4: the space trash columns exist only with the trash.
            if (!$this->trashEnabled) {
                $this->unmap($metadata, ['trashedAt', 'trashedBy', 'trashBatchId', 'trashWasArchived', 'trashPageCount']);
            }
            // 2.7: the creator-only columns exist only with the option.
            if (!$this->creatorOnlyEnabled) {
                $this->unmap($metadata, ['creatorId', 'creatorOnly']);
            }

            return;
        }

        if ($class === WikiApiIdempotencyRecord::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->apiIdempotencyTableName]));

            return;
        }

        if ($class === WikiPage::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->pagesTableName]));
            $this->unmapPublication($metadata, ['publishedAt', 'publishVersion']);

            return;
        }

        if ($class === WikiPageRevision::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->revisionsTableName]));
            $this->remapAuthorAssociation($metadata);

            return;
        }

        if ($class === WikiPageLink::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->linksTableName]));
            $this->remapAuthorAssociation($metadata, 'createdBy');

            return;
        }

        if ($class === WikiCollabDocument::class || $class === WikiCollabUpdate::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $class === WikiCollabDocument::class ? $this->collabDocumentsTableName : $this->collabUpdatesTableName]));

            return;
        }

        if ($class === WikiRevisionLabel::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->revisionLabelsTableName]));

            return;
        }

        if (isset($this->commentTables()[$class])) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->commentTables()[$class]]));
            foreach (['createdBy', 'resolvedBy', 'author', 'user'] as $field) {
                $this->remapAuthorAssociation($metadata, $field);
            }

            return;
        }

        if (isset($this->quickAccessTables()[$class])) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->quickAccessTables()[$class]]));

            return;
        }

        if ($class === WikiImportRef::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->importRefsTableName]));

            return;
        }

        if ($class === WikiPageTemplate::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->templatesTableName]));
            $this->remapAuthorAssociation($metadata, 'createdBy', false);

            return;
        }

        if ($class === WikiTrashEntry::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->trashTableName]));

            return;
        }

        if ($class === WikiAttachment::class) {
            $metadata->setPrimaryTable(array_merge($metadata->table, ['name' => $this->attachmentsTableName]));
            $this->remapAuthorAssociation($metadata, 'uploadedBy');
        }
    }

    /**
     * 2.3: without `published_spaces` the publication fields are not mapped (no column in the schema, never read or
     * written); the entity keeps their defaults (not published).
     *
     * @param ClassMetadata<object> $metadata
     * @param list<string> $fields
     */
    private function unmapPublication(ClassMetadata $metadata, array $fields): void
    {
        if ($this->publishedSpacesEnabled) {
            return;
        }
        $this->unmap($metadata, $fields);
    }

    /**
     * Drops the fields from the mapping (no column in the schema, never read or written; the entity keeps its defaults).
     *
     * @param ClassMetadata<object> $metadata
     * @param list<string> $fields
     */
    private function unmap(ClassMetadata $metadata, array $fields): void
    {
        foreach ($fields as $field) {
            unset($metadata->fieldNames[$metadata->fieldMappings[$field]->columnName ?? ''], $metadata->fieldMappings[$field]);
        }
    }

    /**
     * The comment tables (1.16) by entity class, parents first.
     *
     * @return array<class-string, string>
     */
    private function commentTables(): array
    {
        return [
            WikiCommentThread::class   => $this->commentTablePrefix . '_comment_threads',
            WikiComment::class         => $this->commentTablePrefix . '_comments',
            WikiCommentReaction::class => $this->commentTablePrefix . '_comment_reactions',
        ];
    }

    /**
     * The 1.45 tables by entity class.
     *
     * @return array<class-string, string>
     */
    private function quickAccessTables(): array
    {
        return [
            WikiPageFavourite::class => $this->quickAccessTablePrefix . '_page_favourites',
            WikiPageVisit::class     => $this->quickAccessTablePrefix . '_page_visits',
            WikiPageReference::class => $this->quickAccessTablePrefix . '_page_references',
        ];
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function remapAuthorAssociation(ClassMetadata $metadata, string $field = 'author', bool $index = true): void
    {
        if (!isset($metadata->associationMappings[$field])) {
            return;
        }

        if ($this->userReference === self::USER_REFERENCE_ID) {
            $this->mapUserReference($metadata, $field, $index);

            return;
        }

        $mapping      = $metadata->associationMappings[$field];
        $targetEntity = ltrim($this->userClass, '\\');

        // doctrine/orm ^3 stores association mappings as AssociationMapping objects only.
        $newMapping              = array_replace_recursive($mapping->toArray(), ['targetEntity' => $targetEntity]);
        $newMapping['fieldName'] = $mapping->fieldName;
        unset($metadata->associationMappings[$field]);
        $metadata->mapManyToOne($newMapping);
    }

    /**
     * 1.36.0 (`database.user_reference: id`, REQ-ARCH-001 rule 2): the user field becomes a string column holding the
     * user's id, under the join column's name and nullability, with an index and no foreign key (a row outlives its
     * user: the history is never deleted with the account). The binary NO PAD collation is set on MySQL / MariaDB by
     * {@see WikiSpaceCollationListener} when the schema is generated (REQ-SEC-006 item 3). Works on attribute and XML
     * metadata alike: only the loaded metadata is read. 2.19: `$index` false when the entity already declares an index on
     * the column (the templates' `wiki_template_created_by`), so the schema gets no second one.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapUserReference(ClassMetadata $metadata, string $fieldName, bool $index = true): void
    {
        $mapping = $metadata->associationMappings[$fieldName];
        $join    = $mapping instanceof ToOneOwningSideMapping ? ($mapping->joinColumns[0] ?? null) : null;
        $column  = $join instanceof JoinColumnMapping ? $join->name : $fieldName . '_id';
        unset($metadata->associationMappings[$fieldName]);
        $metadata->mapField([
            'fieldName'  => $fieldName,
            'type'       => WikiUserRefType::NAME,
            'columnName' => $column,
            'length'     => WikiStoredUserRef::MAX_LENGTH,
            'nullable'   => !$join instanceof JoinColumnMapping || $join->nullable !== false,
        ]);
        if ($index) {
            $metadata->table['indexes']['idx_' . substr(sha1($metadata->getTableName() . '.' . $column), 0, 16)] = ['columns' => [$column]];
        }
    }
}
