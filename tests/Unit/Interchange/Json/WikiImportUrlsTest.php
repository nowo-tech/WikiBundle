<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange\Json;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class WikiImportUrlsTest extends TestCase
{
    public function testGeneratesThePageAndAttachmentUrls(): void
    {
        $routes = new RouteCollection();
        $routes->add('view', new Route('/w/{spaceSlug}/{pageSlug}'));
        $routes->add('file', new Route('/w/{spaceSlug}/files/{attachmentId}', requirements: ['attachmentId' => '[0-9a-f-]{36}']));
        $space = new WikiSpace('docs', 'Docs', WikiSpaceOwnerScope::Team, 't');
        $urls  = new WikiImportUrls(new UrlGenerator($routes, new RequestContext()), [
            'page_view'           => ['path' => '', 'name' => 'view'],
            'attachment_download' => ['path' => '', 'name' => 'file'],
        ]);

        self::assertSame('/w/docs/intro', $urls->pageUrl($space, 'intro'));
        self::assertSame('/w/docs/files/11111111-2222-4333-8444-555555555555', $urls->attachmentUrl($space, '11111111-2222-4333-8444-555555555555'));
        self::assertNull($urls->attachmentUrl($space, 'not-an-id'), 'a route the parameters do not fit');
        self::assertTrue($urls->canLinkAttachments());
    }

    public function testWithoutRouterOrRouteNothingIsGenerated(): void
    {
        $space = new WikiSpace('docs', 'Docs', WikiSpaceOwnerScope::Team, 't');

        self::assertNull((new WikiImportUrls())->pageUrl($space, 'intro'));
        self::assertFalse((new WikiImportUrls())->canLinkAttachments());
        self::assertNull((new WikiImportUrls(new UrlGenerator(new RouteCollection(), new RequestContext()), []))->attachmentUrl($space, 'x'));
    }
}
