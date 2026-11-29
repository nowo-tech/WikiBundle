<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;

/**
 * 2.3: the publication state of a page after a publish or unpublish call.
 */
final readonly class WikiPagePublication
{
    /**
     * @param string $pageId page id
     * @param string $spaceId its space id
     * @param DateTimeImmutable|null $publishedAt when it was marked published; null while it is not
     * @param int $version the publish version (send it back as the expected version of the next call)
     * @param bool $public whether anyone can read it now (also its space published, the page live and saved once)
     */
    public function __construct(
        public string $pageId,
        public string $spaceId,
        public ?DateTimeImmutable $publishedAt,
        public int $version,
        public bool $public,
    ) {
    }

    /** Whether the page is marked published. */
    public function isPublished(): bool
    {
        return $this->publishedAt instanceof DateTimeImmutable;
    }
}
