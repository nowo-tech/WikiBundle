<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\DependencyInjection;

use Nowo\WikiBundle\Attachment\WikiAttachmentService;
use Nowo\WikiBundle\Backlink\WikiPageReferenceIndex;
use Nowo\WikiBundle\DependencyInjection\WikiExtension;
use Nowo\WikiBundle\Doctrine\WikiExactKeyColumns;
use Nowo\WikiBundle\Doctrine\WikiMetadataListener;
use Nowo\WikiBundle\Import\DenyingWikiImportPolicy;
use Nowo\WikiBundle\Import\WikiImporter;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\Import\WikiImportPolicyInterface;
use Nowo\WikiBundle\Import\WikiImportRefs;
use Nowo\WikiBundle\Import\WikiImportRefsInterface;
use Nowo\WikiBundle\Space\WikiSpacePurger;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;

/**
 * 2.15 (Beacon spec 325): `import_api` registers nothing while off (no table either) and, on, the public port, the
 * host's policy or the denying one, the attachments and the backlink index when they are on.
 */
final class WikiExtensionImportApiTest extends TestCase
{
    public function testOffRegistersNothing(): void
    {
        $container = $this->load([]);

        self::assertFalse($container->hasAlias(WikiImportInterface::class));
        self::assertFalse($container->hasDefinition(WikiImporter::class));
        self::assertFalse($container->hasAlias(WikiImportRefsInterface::class));
        self::assertFalse($container->hasDefinition(WikiImportRefs::class));
        self::assertFalse($container->getDefinition(WikiMetadataListener::class)->getArgument('$importApiEnabled'));
        self::assertSame('wiki_import_refs', $container->getDefinition(WikiMetadataListener::class)->getArgument('$importRefsTableName'));
        self::assertFalse($container->getDefinition(WikiExactKeyColumns::class)->getArgument('$importApi'));
        self::assertFalse($container->getDefinition(WikiSpacePurger::class)->getArgument('$tables')['import_refs']);
    }

    public function testOnRegistersThePortWithTheDenyingPolicy(): void
    {
        $container = $this->load(['import_api' => ['enabled' => true], 'table_prefix' => 'kb', 'import_export' => ['max_document_bytes' => 4096]]);

        self::assertTrue($container->getAlias(WikiImportInterface::class)->isPublic());
        self::assertSame(WikiImporter::class, (string) $container->getAlias(WikiImportInterface::class));
        self::assertSame(DenyingWikiImportPolicy::class, (string) $container->getAlias(WikiImportPolicyInterface::class));
        $importer = $container->getDefinition(WikiImporter::class);
        self::assertTrue($importer->getArgument('$enabled'));
        self::assertSame(4096, $importer->getArgument('$maxDocumentBytes'));
        self::assertSame(10, $importer->getArgument('$maxDepth'));
        self::assertSame('tiptap', $importer->getArgument('$editorType'));
        self::assertNull($importer->getArgument('$attachments'));
        self::assertNull($importer->getArgument('$backlinks'));
        self::assertTrue($container->getDefinition(WikiMetadataListener::class)->getArgument('$importApiEnabled'));
        self::assertSame('kb_import_refs', $container->getDefinition(WikiMetadataListener::class)->getArgument('$importRefsTableName'));
        self::assertTrue($container->getDefinition(WikiExactKeyColumns::class)->getArgument('$importApi'));
        self::assertTrue($container->getDefinition(WikiSpacePurger::class)->getArgument('$tables')['import_refs']);
        // 2.18 (#599): the mapping reads and forget(), public, with the same policy; the trash tells trashed pages apart.
        self::assertTrue($container->getAlias(WikiImportRefsInterface::class)->isPublic());
        self::assertSame(WikiImportRefs::class, (string) $container->getAlias(WikiImportRefsInterface::class));
        $refs = $container->getDefinition(WikiImportRefs::class);
        self::assertTrue($refs->getArgument('$enabled'));
        self::assertEquals(new Reference(WikiImportPolicyInterface::class), $refs->getArgument('$policy'));
        self::assertFalse($refs->getArgument('$trashEnabled'));
        self::assertTrue($this->load(['import_api' => ['enabled' => true], 'trash' => ['enabled' => true]])->getDefinition(WikiImportRefs::class)->getArgument('$trashEnabled'));
    }

    public function testHostPolicyAttachmentsAndBacklinks(): void
    {
        $container = $this->load(['import_api' => ['enabled' => true, 'policy' => 'app.wiki_import_policy'], 'attachments' => ['enabled' => true], 'backlinks' => ['enabled' => true], 'editor' => ['type' => 'markdown']]);

        self::assertSame('app.wiki_import_policy', (string) $container->getAlias(WikiImportPolicyInterface::class));
        $importer = $container->getDefinition(WikiImporter::class);
        self::assertEquals(new Reference(WikiAttachmentService::class), $importer->getArgument('$attachments'));
        self::assertEquals(new Reference(WikiPageReferenceIndex::class), $importer->getArgument('$backlinks'));
        self::assertSame('markdown', $importer->getArgument('$editorType'));
    }

    public function testTheSwitchMustBeALiteralBoolean(): void
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag());
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        $container->registerExtension(new WikiExtension());
        $container->loadFromExtension('nowo_wiki', ['user_class' => 'App\\Entity\\User', 'import_api' => ['enabled' => '%env(bool:WIKI_IMPORT)%']]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo_wiki.import_api.enabled must be a literal boolean');
        (new MergeExtensionConfigurationPass())->process($container);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new WikiExtension())->load([['user_class' => 'App\\Entity\\User'] + $config], $container);

        return $container;
    }
}
