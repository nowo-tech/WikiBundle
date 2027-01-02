<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Doctrine;

use Nowo\MigrationsKitContracts\Collation\ExactKeyColumn;
use Nowo\WikiBundle\Doctrine\WikiExactKeyColumns;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function array_values;
use function in_array;
use function str_starts_with;

/**
 * REQ-SEC-006: the declaration names the owner, host-object, person and backlink key columns of the wiki tables, on
 * the *configured* table names, and declares the columns of a feature that is off inactive instead of omitting them.
 */
final class WikiExactKeyColumnsTest extends TestCase
{
    /** Everything on, with the default table names. */
    private function all(): WikiExactKeyColumns
    {
        return new WikiExactKeyColumns(userIds: true, comments: true, favourites: true, recents: true, backlinks: true, creatorOnly: true, importApi: true, templates: true);
    }

    public function testItDeclaresEveryKeyColumnOfTheWikiTables(): void
    {
        $columns = $this->all()->exactKeyColumns();

        self::assertSame([
            'wiki_spaces.owner_scope_id',
            'wiki_spaces.creator_id',
            'wiki_page_links.object_type',
            'wiki_page_links.object_id',
            'wiki_page_favourites.user_id',
            'wiki_page_visits.user_id',
            'wiki_page_references.target_page_id',
            'wiki_page_revisions.author_id',
            'wiki_page_links.created_by_id',
            'wiki_attachments.uploaded_by_id',
            'wiki_comment_threads.created_by_id',
            'wiki_comment_threads.resolved_by_id',
            'wiki_comments.author_id',
            'wiki_comment_reactions.user_id',
            'wiki_import_refs.source',
            'wiki_import_refs.external_id',
            'wiki_import_refs.parent_external_id',
            'wiki_import_refs.source_parent_external_id',
            'wiki_page_templates.created_by',
        ], array_map(static fn (ExactKeyColumn $column): string => $column->describe(), $columns));

        foreach ($columns as $column) {
            self::assertTrue($column->active, $column->describe());
            self::assertNull($column->condition);
            self::assertSame(WikiExactKeyColumns::OWNER, $column->owner);
            self::assertNotSame('', $column->purpose, $column->describe());
        }
    }

    public function testEveryTableNameComesFromTheConfiguration(): void
    {
        $columns = (new WikiExactKeyColumns(
            spacesTableName: 'app_spaces',
            revisionsTableName: 'app_page_revisions',
            linksTableName: 'app_page_links',
            attachmentsTableName: 'app_attachments',
            commentTablePrefix: 'app',
            quickAccessTablePrefix: 'app',
            userIds: true,
            comments: true,
            favourites: true,
            recents: true,
            backlinks: true,
            creatorOnly: true,
            importRefsTableName: 'app_import_refs',
            importApi: true,
        ))->exactKeyColumns();

        foreach ($columns as $column) {
            self::assertTrue(str_starts_with($column->table, 'app_'), $column->describe());
        }
    }

    public function testTheOwnerAndHostObjectColumnsAreAlwaysActive(): void
    {
        // Default configuration: the space owner and the page links are exact whatever is switched off.
        foreach ((new WikiExactKeyColumns())->exactKeyColumns() as $column) {
            if (($column->table === 'wiki_spaces' && $column->column === 'owner_scope_id') || ($column->table === 'wiki_page_links' && $column->column !== 'created_by_id')) {
                self::assertTrue($column->active, $column->describe());
                self::assertNull($column->condition);
            }
        }
    }

    public function testTheUserIdColumnsAreInactiveWithTheEntityUserReference(): void
    {
        foreach ((new WikiExactKeyColumns(comments: true))->exactKeyColumns() as $column) {
            if (!in_array($column->column, ['author_id', 'created_by_id', 'resolved_by_id', 'uploaded_by_id'], true) && $column->table !== 'wiki_comment_reactions') {
                continue;
            }
            self::assertFalse($column->active, $column->describe());
            self::assertSame(WikiExactKeyColumns::USER_ID_CONDITION, $column->condition, $column->describe());
        }
    }

    public function testACommentColumnReportsTheSettingThatIsActuallyOff(): void
    {
        // Comments off, ids on: the comment tables do not exist at all, so that is what is reported.
        foreach ((new WikiExactKeyColumns(userIds: true, comments: false))->exactKeyColumns() as $column) {
            if (!str_starts_with($column->table, 'wiki_comment')) {
                continue;
            }
            self::assertFalse($column->active, $column->describe());
            self::assertSame(WikiExactKeyColumns::COMMENTS_CONDITION, $column->condition, $column->describe());
        }
    }

    public function testTheQuickAccessColumnsAreGatedOnTheirOwnSettings(): void
    {
        $conditions = [
            'wiki_page_favourites' => WikiExactKeyColumns::FAVOURITES_CONDITION,
            'wiki_page_visits'     => WikiExactKeyColumns::RECENTS_CONDITION,
            'wiki_page_references' => WikiExactKeyColumns::BACKLINKS_CONDITION,
        ];

        foreach ((new WikiExactKeyColumns())->exactKeyColumns() as $column) {
            if (!isset($conditions[$column->table])) {
                continue;
            }
            self::assertFalse($column->active, $column->describe());
            self::assertSame($conditions[$column->table], $column->condition, $column->describe());
        }

        foreach ((new WikiExactKeyColumns(favourites: true, recents: true, backlinks: true))->exactKeyColumns() as $column) {
            if (isset($conditions[$column->table])) {
                self::assertTrue($column->active, $column->describe());
            }
        }
    }

    public function testTheCreatorColumnIsGatedOnCreatorOnly(): void
    {
        // 2.7: the creator of a space exists only with creator_only.enabled.
        $creator = static fn (WikiExactKeyColumns $declaration): ExactKeyColumn => array_values(array_filter($declaration->exactKeyColumns(), static fn (ExactKeyColumn $column): bool => $column->column === 'creator_id'))[0];

        $off = $creator(new WikiExactKeyColumns());
        self::assertFalse($off->active);
        self::assertSame(WikiExactKeyColumns::CREATOR_ONLY_CONDITION, $off->condition);
        $on = $creator(new WikiExactKeyColumns(creatorOnly: true));
        self::assertTrue($on->active);
        self::assertNull($on->condition);
        self::assertSame('wiki_spaces', $on->table);
    }

    public function testTheImportColumnsAreGatedOnTheImportPort(): void
    {
        // 2.15: the import mappings exist only with import_api.enabled.
        $import = static fn (WikiExactKeyColumns $declaration): array => array_values(array_filter($declaration->exactKeyColumns(), static fn (ExactKeyColumn $column): bool => $column->table === 'wiki_import_refs'));

        foreach ($import(new WikiExactKeyColumns()) as $column) {
            self::assertFalse($column->active, $column->describe());
            self::assertSame(WikiExactKeyColumns::IMPORT_API_CONDITION, $column->condition);
        }
        foreach ($import(new WikiExactKeyColumns(importApi: true)) as $column) {
            self::assertTrue($column->active, $column->describe());
            self::assertNull($column->condition);
        }
        self::assertCount(4, $import(new WikiExactKeyColumns()));
    }

    public function testTheTemplateCreatorIsGatedOnTemplatesAndTheUserIds(): void
    {
        // 2.19: the creator of a space template exists only with templates.enabled, and is a string only with id mode.
        $creator = static fn (WikiExactKeyColumns $declaration): ExactKeyColumn => array_values(array_filter($declaration->exactKeyColumns(), static fn (ExactKeyColumn $column): bool => $column->table === 'wiki_page_templates'))[0];

        $off = $creator(new WikiExactKeyColumns(userIds: true));
        self::assertFalse($off->active);
        self::assertSame(WikiExactKeyColumns::TEMPLATES_CONDITION, $off->condition);
        $entity = $creator(new WikiExactKeyColumns(templates: true));
        self::assertFalse($entity->active);
        self::assertSame(WikiExactKeyColumns::USER_ID_CONDITION, $entity->condition);
        $on = $creator(new WikiExactKeyColumns(userIds: true, templates: true));
        self::assertTrue($on->active);
        self::assertNull($on->condition);
        self::assertSame('created_by', $on->column);
    }

    public function testItIsSafeToCallMoreThanOnce(): void
    {
        // REQ-RUNTIME-002: nothing is memoised, so a worker that keeps the service gets the same answer every time.
        $declaration = $this->all();

        self::assertEquals($declaration->exactKeyColumns(), $declaration->exactKeyColumns());
    }

    /** 2.18 (#601): with a host favourite store the kit's favourites table is not declared at all. */
    public function testAHostFavouriteStoreLeavesTheFavouritesTableOut(): void
    {
        $keys = array_map(static fn (ExactKeyColumn $column): string => $column->key(), (new WikiExactKeyColumns(favourites: false, recents: true, favouritesHostStore: true))->exactKeyColumns());

        self::assertNotContains('wiki_page_favourites.user_id', $keys);
        self::assertContains('wiki_page_visits.user_id', $keys);
        self::assertSame(array_values($keys), $keys);
    }
}
