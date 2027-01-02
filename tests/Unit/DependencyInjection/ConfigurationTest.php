<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\DependencyInjection;

use Nowo\WikiBundle\Controller\WikiManageController;
use Nowo\WikiBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;

use function json_encode;

use const E_USER_DEPRECATED;

final class ConfigurationTest extends TestCase
{
    public function testSpaceIconPrefixesAreConfigurableAndValidated(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'space_icon' => ['allowed_prefixes' => ['tabler', 'lucide']]]]);
        self::assertSame(['tabler', 'lucide'], $config['space_icon']['allowed_prefixes']);

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'space_icon' => ['allowed_prefixes' => ['Bad Prefix']]]]);
    }

    /** 2.14.0 (WK-IMPORT-HOST): the Import & export dialog's template and button order default to the 2.13 dialog's, validated. */
    public function testTheImportExportDialogSettings(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(['actions_order' => 'primary_first', 'register_modal' => true], $config['web_ui']['import_export_dialog']);
        self::assertNull($config['web_ui']['templates']['import_export_form']);

        $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'web_ui' => ['import_export_dialog' => ['actions_order' => 'cancel_first', 'register_modal' => false], 'templates' => ['import_export_form' => 'host/_import.html.twig']]]]);
        self::assertSame(['actions_order' => 'cancel_first', 'register_modal' => false], $config['web_ui']['import_export_dialog']);
        self::assertSame('host/_import.html.twig', $config['web_ui']['templates']['import_export_form']);

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'web_ui' => ['import_export_dialog' => ['actions_order' => 'reversed']]]]);
    }

    public function testDefaultConfig(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
        ]]);

        self::assertSame('wiki_', $config['table_prefix']);
        self::assertSame('notion', $config['editor']['tiptap_config']);
        self::assertSame(Configuration::EDITOR_TIPTAP, $config['editor']['type']);
        self::assertNull($config['editor']['markdown_form_type']);
        self::assertSame('nowo_wiki_index', $config['routes']['index']['name']);
        self::assertFalse($config['ai']['enabled']);
        self::assertSame('wiki_assistant', $config['ai']['agent']);
        self::assertSame(30, $config['ai']['http_timeout']);
        self::assertTrue($config['import_export']['enabled']);
        self::assertSame([], $config['search']['excluded_spaces']);
        self::assertTrue($config['collaboration']['save_conflict']);
        self::assertSame(8388608, $config['import_export']['max_document_bytes']);
        self::assertSame(33554432, $config['import_export']['max_json_bytes']);
        self::assertNull($config['security']['import_roles']);
        self::assertNull($config['security']['roles']['import']);
        self::assertSame(['ROLE_ADMIN'], Configuration::resolveRoles($config['security'])['import']);
        self::assertSame(Configuration::DEFAULT_ROLES, Configuration::resolveRoles($config['security']));
        self::assertSame(['ROLE_USER'], $config['security']['access_roles']);
        self::assertSame(['tabler'], $config['space_icon']['allowed_prefixes']);
        self::assertNull($config['web_ui']['css_framework']);
        self::assertNull($config['web_ui']['layout_template']);
        self::assertNull($config['web_ui']['path_prefix']);
        self::assertNull($config['web_ui']['templates']['index']);
        self::assertNull($config['templates']['layout']);
        self::assertNull($config['route_prefix']);
        self::assertTrue($config['web_ui']['enabled']);
        self::assertSame(['page' => 'tabler:file-text', 'edit' => 'tabler:pencil', 'history' => 'tabler:history'], $config['web_ui']['tab_icons']);
        self::assertSame(['spaces_per_page' => 24, 'revisions_per_page' => 25, 'max_tree_pages' => 500], $config['pagination']);
        self::assertSame(WikiManageController::DEFAULT_PAGINATION, $config['pagination']);
    }

    public function testWriteChannelIconsDefaultsAndOverrides(): void
    {
        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(['web' => 'tabler:world', 'app' => 'tabler:device-desktop', 'api' => 'tabler:api', 'mcp' => 'tabler:robot', 'cli' => 'tabler:terminal-2'], $defaults['history']['write_channel_icons']);

        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'history'    => ['write_channel_icons' => ['mcp' => 'bi:robot', 'web' => null, 'cli' => '']],
        ]]);
        self::assertEquals(['web' => null, 'app' => 'tabler:device-desktop', 'api' => 'tabler:api', 'mcp' => 'bi:robot', 'cli' => ''], $config['history']['write_channel_icons']);
    }

    public function testWriteChannelIconsRejectABadName(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid icon name');
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'history' => ['write_channel_icons' => ['mcp' => 'tabler:Robot X']]]]);
    }

    public function testWriteChannelIconsRejectANonString(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Expected an icon name (string) or null');
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'history' => ['write_channel_icons' => ['api' => true]]]]);
    }

    public function testWriteChannelIconsRejectAnUnknownChannel(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'history' => ['write_channel_icons' => ['fax' => 'tabler:phone']]]]);
    }

    public function testTabIconsCanBeRenamedOrRemoved(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'web_ui'     => ['tab_icons' => ['page' => 'bi:file-earmark', 'edit' => null, 'history' => '']],
        ]]);

        self::assertSame(['page' => 'bi:file-earmark', 'edit' => null, 'history' => ''], $config['web_ui']['tab_icons']);
    }

    public function testTabIconsRejectANonString(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Expected an icon name (string) or null');
        (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'web_ui'     => ['tab_icons' => ['page' => 42]],
        ]]);
    }

    #[DataProvider('validTabIcons')]
    public function testTabIconsAcceptValidNames(?string $icon): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'web_ui'     => ['tab_icons' => ['page' => $icon]],
        ]]);

        self::assertSame($icon, $config['web_ui']['tab_icons']['page']);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function validTabIcons(): iterable
    {
        yield 'tabler prefix' => ['tabler:file-text'];
        yield 'bootstrap prefix' => ['bi:clock-history'];
        yield 'demo bootstrap name' => ['bi:file-earmark-text'];
        yield 'no prefix' => ['pencil'];
        yield 'digits' => ['tabler:number-1'];
        yield 'empty = no icon' => [''];
        yield 'null = no icon' => [null];
    }

    #[DataProvider('invalidTabIcons')]
    public function testTabIconsRejectMalformedNames(string $icon): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid icon name');
        (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'web_ui'     => ['tab_icons' => ['edit' => $icon]],
        ]]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTabIcons(): iterable
    {
        yield 'space' => ['tabler:file text'];
        yield 'uppercase' => ['tabler:File-Text'];
        yield 'dot dot' => ['tabler:..'];
        yield 'traversal' => ['tabler:../x'];
        yield 'slash' => ['tabler/pencil'];
        yield 'two prefixes' => ['a:b:c'];
        yield 'empty prefix' => [':pencil'];
        yield 'empty name' => ['tabler:'];
        yield 'double hyphen' => ['file--text'];
        yield 'leading hyphen' => ['-pencil'];
        yield 'trailing hyphen' => ['pencil-'];
        yield 'underscore' => ['chevron_up'];
        yield 'quote' => ['bi:pencil"'];
        yield 'whitespace only' => [' '];
    }

    public function testPaginationRejectsZeroPageSize(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'pagination' => ['spaces_per_page' => 0],
        ]]);
    }

    public function testDefaultsDoNotTriggerDeprecations(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
    }

    public function testAnExplicitNullRoleListGrantsNothingLikeAnEmptyOne(): void
    {
        set_error_handler(static fn (): bool => true, E_USER_DEPRECATED);

        try {
            foreach ([null, []] as $value) {
                $config = (new Processor())->processConfiguration(new Configuration(), [[
                    'user_class' => 'App\\Entity\\User',
                    'security'   => [
                        'roles' => ['create' => $value, 'admin' => $value, 'import' => $value, 'export' => $value],
                    ],
                ]]);
                $roles = Configuration::resolveRoles($config['security']);

                self::assertSame([], $roles['create'], 'roles.create: ' . json_encode($value));
                self::assertSame([], $roles['admin']);
                self::assertSame([], $roles['import'], 'roles.import: ' . json_encode($value));
                self::assertSame([], $roles['export']);
                self::assertSame(['ROLE_USER'], $roles['edit'], 'an absent key keeps the default');
            }
        } finally {
            restore_error_handler();
        }
    }

    public function testResolveRolesDropsBlankRoles(): void
    {
        self::assertSame(['ROLE_A'], Configuration::resolveRoles(['roles' => ['list' => ['ROLE_A', '', 'x' => 3]]])['list']);
        self::assertSame(['ROLE_B'], Configuration::resolveRoles(['roles' => ['list' => 'ROLE_B']])['list']);
        self::assertSame(['ROLE_USER'], Configuration::resolveRoles(['list_roles' => ['ROLE_C']])['list'], 'the removed 1.x key is not read');
    }

    public function testRolesMustBeListsOfNames(): void
    {
        self::assertTrue(Configuration::isRoleList(['ROLE_A']));
        self::assertFalse(Configuration::isRoleList('ROLE_A'));
        self::assertFalse(Configuration::isRoleList([['ROLE_A']]));

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'security'   => ['roles' => ['list' => 'ROLE_A']],
        ]]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function removedKeys(): iterable
    {
        yield 'route_prefix' => [['route_prefix' => '/admin'], 'nowo_wiki.route_prefix', 'web_ui.path_prefix'];
        yield 'templates.layout' => [['templates' => ['layout' => 'base.html.twig']], 'nowo_wiki.templates.layout', 'web_ui.layout_template'];
        yield 'firewall' => [['firewall' => 'admin'], 'nowo_wiki.firewall', 'never had an effect'];
        yield 'database.driver' => [['database' => ['driver' => 'doctrine_orm']], 'nowo_wiki.database.driver', 'Doctrine ORM'];
        yield 'database.platform' => [['database' => ['platform' => 'mysql']], 'nowo_wiki.database.platform', 'Doctrine connection'];
        yield 'web_ui.css_framework' => [['web_ui' => ['css_framework' => 'tailwind']], 'nowo_wiki.web_ui.css_framework', 'nowo_ui_kit.css_framework'];
        yield 'security.list_roles' => [['security' => ['list_roles' => ['ROLE_A']]], 'nowo_wiki.security.list_roles', 'security.roles.list'];
        yield 'security.admin_roles (null)' => [['security' => ['admin_roles' => null]], 'nowo_wiki.security.admin_roles', 'security.roles.admin'];
    }

    /**
     * 2.0: every key 1.x deprecated (1.6, 1.10) fails with the key to use instead.
     *
     * @param array<string, mixed> $config
     */
    #[DataProvider('removedKeys')]
    public function testARemovedKeyFailsWithItsReplacement(array $config, string $key, string $instead): void
    {
        try {
            (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User'] + $config]);
            self::fail('The removed key must be refused.');
        } catch (InvalidConfigurationException $exception) {
            self::assertStringContainsString('"' . $key . '" was removed in 2.0', $exception->getMessage());
            self::assertStringContainsString($instead, $exception->getMessage());
            self::assertStringContainsString('UPGRADING "To 2.0.0"', $exception->getMessage());
        }
        self::assertSame('scalar', Configuration::refuseRemovedKeys('scalar'));
    }

    public function testThePrivateEntityManagerOptionIsGoneButTrueStaysAccepted(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'database' => ['private_entity_manager' => true]]]);
        } finally {
            restore_error_handler();
        }
        self::assertTrue($config['database']['private_entity_manager']);
        self::assertCount(1, $deprecations);
        self::assertStringContainsString('has no effect since 2.0', $deprecations[0]);
        self::assertStringNotContainsString('private_entity_manager.private_entity_manager', $deprecations[0], 'audit ZBL-1: the path once');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('private_entity_manager: false is no longer supported');
        set_error_handler(static fn (): bool => true, E_USER_DEPRECATED);
        try {
            (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'database' => ['private_entity_manager' => false]]]);
        } finally {
            restore_error_handler();
        }
    }

    public function testAiHttpTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'ai'         => ['http_timeout' => 0],
        ]]);
    }

    public function testMarkdownEditorWithAHostFormType(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'editor'     => ['type' => 'markdown', 'markdown_form_type' => TextareaType::class],
        ]]);

        self::assertSame(Configuration::EDITOR_MARKDOWN, $config['editor']['type']);
        self::assertSame(TextareaType::class, $config['editor']['markdown_form_type']);
    }

    public function testMilkdownEditor(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'editor'     => ['type' => 'milkdown', 'milkdown' => ['page_resolver' => 'app.pages']],
        ]]);

        self::assertSame(Configuration::EDITOR_MILKDOWN, $config['editor']['type']);
        self::assertSame('app.pages', $config['editor']['milkdown']['page_resolver']);
        self::assertTrue(Configuration::storesMarkdown(Configuration::EDITOR_MILKDOWN));
        self::assertTrue(Configuration::storesMarkdown(Configuration::EDITOR_MARKDOWN));
        self::assertFalse(Configuration::storesMarkdown(Configuration::EDITOR_TIPTAP));

        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(Configuration::EDITOR_TIPTAP, $defaults['editor']['type']);
        self::assertSame(['page_resolver' => null, 'copy_markdown' => false, 'host_files' => 'auto', 'file_cards' => 'link', 'file_previews' => true, 'stable_heading_ids' => true, 'link_picker' => ['enabled' => false, 'cross_wiki' => true, 'rate_limiter' => null]], $defaults['editor']['milkdown']);
        // 1.40: the link picker routes.
        self::assertSame(['path' => '/tools/wiki/spaces/{spaceSlug}/link-candidates', 'name' => 'nowo_wiki_link_candidates'], $defaults['routes']['link_candidates']);
        self::assertSame(['path' => '/tools/wiki/spaces/{spaceSlug}/link-candidates/{pageId}/sections', 'name' => 'nowo_wiki_link_sections'], $defaults['routes']['link_sections']);
    }

    public function testCollaborationDefaultsAndValidation(): void
    {
        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertFalse($defaults['collaboration']['enabled']);
        self::assertSame('/.well-known/mercure', $defaults['collaboration']['hub_url']);
        self::assertSame(200, $defaults['collaboration']['compact_after']);
        self::assertSame(16777216, $defaults['collaboration']['max_log_bytes']);
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/collab/{action}', $defaults['routes']['page_collab']['path']);

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [[
            'user_class'    => 'App\\Entity\\User',
            'collaboration' => ['compact_after' => 500, 'max_log_entries' => 100],
        ]]);
    }

    public function testTrashDefaults(): void
    {
        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(['enabled' => false, 'retention_days' => 30, 'filters' => false, 'retention_resolver' => null], $defaults['trash']);
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/trash/{batchId}/purge', $defaults['routes']['trash_purge']['path']);
        self::assertSame('nowo_wiki_page_delete', $defaults['routes']['page_delete']['name']);
        self::assertNull($defaults['web_ui']['templates']['trash']);
        self::assertNull($defaults['web_ui']['date_formatter']);

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'trash' => ['retention_days' => 0]]]);
    }

    public function testCommentsDefaultsAndShortcutValidation(): void
    {
        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(['enabled' => false, 'rate_limiter' => null, 'page_rate_limiter' => null, 'limits' => ['threads_per_page' => 500, 'total_threads_per_page' => 1000, 'user_threads_per_page' => 50, 'comments_per_thread' => 500, 'reactions_per_comment' => 20, 'user_reactions_per_comment' => 10], 'state_store' => null, 'moderation_panel' => false, 'error_notices' => false, 'dock_min_width' => 'md', 'layout' => 'inline', 'thread_list' => 'plain', 'read_view_source' => false, 'shortcut' => null], $defaults['comments']);
        // 1.29 layout defaults keep the 1.28 page.
        self::assertFalse($defaults['web_ui']['tree_rail']);
        self::assertSame('before', $defaults['web_ui']['narrow_tree_position']);
        self::assertSame('full', $defaults['web_ui']['reading_width']);
        self::assertSame(['layout' => 'stacked', 'title' => 'both', 'tabs' => 'row', 'toolbar_position' => 'header', 'edit_toolbar' => ['current_tab' => 'shown', 'back' => 'none'], 'path' => 'none'], $defaults['web_ui']['page_header']);
        // 1.33 defaults keep the 1.32 edit form.
        self::assertSame(['layout' => 'form'], $defaults['web_ui']['edit_view']);
        self::assertSame('never', $defaults['web_ui']['children']);
        self::assertFalse($defaults['web_ui']['breadcrumb_current_label']);
        // 1.30 layout defaults keep the 1.29 page.
        self::assertSame('rail', $defaults['web_ui']['tree_collapsed_mode']);
        self::assertSame('center', $defaults['web_ui']['reading_align']);
        self::assertSame(['seamless_swap' => false], $defaults['web_ui']['read_view']);
        self::assertNull($defaults['web_ui']['slots']['page_header_toolbar']);
        $on = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'web_ui' => ['tree_collapsed_mode' => 'hidden', 'reading_align' => 'start', 'page_header' => ['title' => 'body', 'tabs' => 'toolbar', 'toolbar_position' => 'card'], 'slots' => ['page_header_toolbar' => 'wiki/_toolbar.html.twig']]]]);
        self::assertSame(['title' => 'body', 'tabs' => 'toolbar', 'toolbar_position' => 'card', 'layout' => 'stacked', 'edit_toolbar' => ['current_tab' => 'shown', 'back' => 'none'], 'path' => 'none'], $on['web_ui']['page_header']);
        self::assertSame('hidden', $on['web_ui']['tree_collapsed_mode']);
        self::assertSame('start', $on['web_ui']['reading_align']);
        self::assertSame('wiki/_toolbar.html.twig', $on['web_ui']['slots']['page_header_toolbar']);
        foreach ([['tree_collapsed_mode' => 'gone'], ['reading_align' => 'end'], ['page_header' => ['tabs' => 'menu']], ['page_header' => ['toolbar_position' => 'footer']], ['page_header' => ['title' => 'none']], ['page_header' => ['path' => 'header']], ['children' => 'some']] as $bad) {
            try {
                (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'web_ui' => $bad]]);
                self::fail('Accepted a bad layout value.');
            } catch (InvalidConfigurationException $exception) {
                self::assertStringContainsString('web_ui', $exception->getMessage());
            }
        }
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/comments/{path}', $defaults['routes']['page_comments']['path']);
        self::assertSame('nowo_wiki_space_panel_state', $defaults['routes']['space_panel_state']['name']);
        $ok = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'comments' => ['shortcut' => 'Control+Alt+M']]]);
        self::assertSame('Control+Alt+M', $ok['comments']['shortcut']);

        foreach (['C', 'Alt+', 'Alt+Shift+Enter', 'Hyper+C', ['Alt+C']] as $bad) {
            try {
                (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'comments' => ['shortcut' => $bad]]]);
                self::fail('Accepted a bad shortcut.');
            } catch (InvalidConfigurationException $exception) {
                self::assertStringContainsString('comments', $exception->getMessage());
            }
        }
    }

    public function testTreeDefaults(): void
    {
        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(['enabled' => false, 'context_menu' => false, 'multi_select' => false, 'max_batch' => 100, 'bulk_rate_limiter' => null, 'max_depth' => 10, 'lazy' => false, 'lazy_max_pages' => 10000, 'lazy_probe_max' => 1000, 'children_rate_limiter' => null, 'state_store' => null, 'default_expanded' => 'current_path'], $defaults['tree']);
        // 2.12.0: the hover preview and the bulk / preview routes.
        self::assertSame(['enabled' => false, 'rate_limiter' => null, 'excerpt_length' => 200], $defaults['preview']);
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/tree/bulk/{action}', $defaults['routes']['space_tree_bulk']['path']);
        self::assertSame('nowo_wiki_page_preview', $defaults['routes']['page_preview']['name']);
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/preview/people/{handle}', $defaults['routes']['person_preview']['path']);
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/move', $defaults['routes']['page_move']['path']);
        self::assertSame('nowo_wiki_space_tree', $defaults['routes']['space_tree']['name']);
        self::assertNull($defaults['web_ui']['templates']['page_move']);

        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'tree' => ['max_depth' => 0]]]);
    }

    public function testEditorTypeAndMarkdownFormTypeAreValidated(): void
    {
        foreach ([['type' => 'wysiwyg'], ['markdown_form_type' => 'App\\Form\\Missing'], ['markdown_form_type' => ['x']]] as $editor) {
            try {
                (new Processor())->processConfiguration(new Configuration(), [[
                    'user_class' => 'App\\Entity\\User',
                    'editor'     => $editor,
                ]]);
                self::fail('Invalid editor configuration accepted.');
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSanitizerAllowlistIsConfigurableButNeverUnsafe(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'user_class' => 'App\\Entity\\User',
            'sanitizer'  => ['extra_allowed_elements' => ['details' => ['open'], 'summary' => []], 'extra_allowed_attributes' => ['data-callout']],
        ]]);
        self::assertSame(['details' => ['open'], 'summary' => []], $config['sanitizer']['extra_allowed_elements']);
        self::assertSame(['data-callout'], $config['sanitizer']['extra_allowed_attributes']);

        $defaults = (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User']]);
        self::assertSame(['extra_allowed_elements' => [], 'extra_allowed_attributes' => []], $defaults['sanitizer']);

        foreach ([['extra_allowed_elements' => ['script' => []]], ['extra_allowed_elements' => ['iframe' => []]], ['extra_allowed_attributes' => ['style']], ['extra_allowed_attributes' => ['onmouseover']]] as $sanitizer) {
            try {
                (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\Entity\\User', 'sanitizer' => $sanitizer]]);
                self::fail('Unsafe sanitizer allowlist accepted.');
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
