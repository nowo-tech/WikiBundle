<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Model;

use Nowo\WikiBundle\ClientApi\Contract\WikiClientWebUrlResolverInterface;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.10.0 (client API v1, "Open in the browser"): what {@see WikiClientWebUrlResolverInterface} builds a web URL for — a
 * wiki, a page (also a search hit), a comment thread or one comment — and who reads it. Ids only: the bundle asks only
 * for items the reader may open in the request's context.
 */
final readonly class WikiClientWebUrlTarget
{
    public const KIND_WIKI = 'wiki';

    public const KIND_PAGE = 'page';

    public const KIND_THREAD = 'thread';

    public const KIND_COMMENT = 'comment';

    /**
     * @param string $kind one of the `KIND_*` constants
     * @param WikiUserRef $reader the person the URL is built for
     * @param string $contextKey the context of the request
     * @param string $wikiSlug the wiki (its slug, the API's id)
     * @param string|null $spaceId the wiki's space id; null for a wiki nobody opened yet
     * @param string|null $pageId the page (pages, threads and comments)
     * @param string|null $pageSlug the page's slug (pages, threads and comments)
     * @param string|null $threadId the thread (threads and comments)
     * @param string|null $commentId the comment (comments)
     */
    public function __construct(
        public string $kind,
        public WikiUserRef $reader,
        public string $contextKey,
        public string $wikiSlug,
        public ?string $spaceId = null,
        public ?string $pageId = null,
        public ?string $pageSlug = null,
        public ?string $threadId = null,
        public ?string $commentId = null,
    ) {
    }
}
