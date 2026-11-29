<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Published\WikiPublicationOperationsInterface;
use Nowo\WikiBundle\Published\WikiPublishedArticleSearchInterface;
use Nowo\WikiBundle\Published\WikiPublishedScope;
use Nowo\WikiBundle\Tests\Api\App\ApiPublishedSpaceSegments;

/**
 * 2.3 (host request "public space segment"): with `published_spaces.space_segment_resolver` the internal space slug
 * (`org-<id>-handbook`) never reaches a public answer — space list, index, page, links, breadcrumbs, search page and
 * search port — and no longer resolves publicly; the public segment (`handbook`) does.
 */
final class PublishedSpaceSegmentWebTest extends ApiTestCase
{
    protected static array $wikiConfig = ['published_spaces' => ['enabled' => true, 'space_segment_resolver' => 'app.kb_segments']];

    private const INTERNAL = ApiPublishedSpaceSegments::INTERNAL . '-handbook';

    public function testTheInternalSlugNeverShowsAndNeverResolves(): void
    {
        $em       = $this->wikiEm();
        $handbook = new WikiSpace(self::INTERNAL, 'Handbook', WikiSpaceOwnerScope::Team, 'owner-1');
        $em->persist($handbook);
        $em->flush();
        $unlisted = new WikiSpace(ApiPublishedSpaceSegments::NO_SEGMENT, 'Unlisted', WikiSpaceOwnerScope::Team, 'owner-1');
        $em->persist($unlisted);
        $em->flush();
        $hidden  = $this->page($unlisted, 'Unlisted Secret Title', 'Hidden gadgets.');
        $faq     = $this->page($handbook, 'FAQ', 'Questions about gadgets.');
        $billing = $this->page($handbook, 'Billing', 'Billing of gadgets.', $faq);
        $guide   = $this->page($handbook, 'Guide', "See [[wiki:{$faq->getId()}]], [plain](/tools/wiki/spaces/" . self::INTERNAL . '/pages/faq) and '
            . 'https://app.example/tools/wiki/spaces/' . self::INTERNAL . "/pages/faq about gadgets. Also [[wiki:{$hidden->getId()}]].\n");
        $ops = self::getContainer()->get(WikiPublicationOperationsInterface::class);
        self::assertInstanceOf(WikiPublicationOperationsInterface::class, $ops);
        $ops->publishSpace($handbook->getId());
        $ops->publishSpace($unlisted->getId());
        $ops->publishPage($hidden->getId());
        foreach ([$faq, $billing, $guide] as $page) {
            $ops->publishPage($page->getId());
        }

        $pages = [
            '/kb/owner-1'                          => '/kb/owner-1/handbook',
            '/kb/owner-1/handbook'                 => '/kb/owner-1/handbook/guide',
            '/kb/owner-1/handbook/guide'           => 'href="/kb/owner-1/handbook/faq"',
            '/kb/owner-1/handbook/billing'         => 'href="/kb/owner-1/handbook/faq"',
            '/kb/owner-1?q=gadgets'                => '/kb/owner-1/handbook/faq',
            '/kb/owner-1?q=gadgets&space=handbook' => '/kb/owner-1/handbook/billing',
        ];
        foreach ($pages as $path => $expected) {
            $this->client->request('GET', $path);
            $html = (string) $this->client->getResponse()->getContent();
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path);
            self::assertStringContainsString($expected, $html, $path);
            self::assertStringNotContainsString('6f0e1234', $html, $path);
            self::assertStringNotContainsString('Unlisted', $html, $path);
        }

        foreach (['/kb/owner-1/' . self::INTERNAL, '/kb/owner-1/' . self::INTERNAL . '/faq', '/kb/owner-1/nope', '/kb/owner-1/wiki'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $path);
        }

        $search = self::getContainer()->get(WikiPublishedArticleSearchInterface::class);
        self::assertInstanceOf(WikiPublishedArticleSearchInterface::class, $search);
        $scope = new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'owner-1');
        $hits  = $search->search($scope, 'gadgets', 10, 'handbook');
        self::assertCount(3, $hits);
        foreach ($hits as $hit) {
            self::assertSame('handbook', $hit->spaceSlug);
            self::assertSame('handbook', $hit->routeParameters['spaceSlug'] ?? null);
            self::assertStringNotContainsString('6f0e1234', $hit->url . $hit->excerpt);
        }
        self::assertSame([], $search->search($scope, 'gadgets', 10, self::INTERNAL));
        $this->client->request('GET', '/kb/owner-1/handbook/guide');
        self::assertStringContainsString('Also <span class="nowo-md-ref nowo-md-ref--hidden">Content not visible</span>.', (string) $this->client->getResponse()->getContent(), 'a page of a space without a public segment is hidden (audit ZEM-v-L1)');
    }
}
