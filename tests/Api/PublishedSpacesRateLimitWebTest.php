<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Published\WikiPublicationOperationsInterface;

/**
 * 2.3 (audit ZEM-L1): `published_spaces.search_rate_limiter` limits the anonymous search per client address (here 2
 * per hour); pages, indexes and a query below the minimum length are never counted.
 */
final class PublishedSpacesRateLimitWebTest extends ApiTestCase
{
    protected static array $wikiConfig = ['published_spaces' => ['enabled' => true, 'search_rate_limiter' => 'limiter.wiki_kb_search', 'search_min_length' => 2]];

    public function testSearchesOverTheLimitAre429(): void
    {
        $ops = self::getContainer()->get(WikiPublicationOperationsInterface::class);
        self::assertInstanceOf(WikiPublicationOperationsInterface::class, $ops);
        $ops->publishSpace($this->eng->getId());

        foreach (['/kb/owner-1', '/kb/owner-1/eng', '/kb/owner-1?q=a'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path);
        }
        foreach ([200, 200, 429] as $i => $status) {
            $this->client->request('GET', '/kb/owner-1', ['q' => 'term' . $i]);
            self::assertSame($status, $this->client->getResponse()->getStatusCode());
        }
        $limited = $this->client->getResponse();
        self::assertNotNull($limited->headers->get('Retry-After'));
        self::assertStringContainsString('no-store', (string) $limited->headers->get('Cache-Control'));

        // The same answer for an unknown scope: the limit is not an existence oracle.
        $this->client->request('GET', '/kb/owner-404', ['q' => 'term']);
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        self::assertSame($limited->getContent(), $this->client->getResponse()->getContent());
    }
}
