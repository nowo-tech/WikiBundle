<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;

/**
 * 2.3: a published space as an anonymous reader sees it. No id, owner, author or member data.
 */
final readonly class WikiPublishedSpace
{
    /**
     * @param string $slug the public `{spaceSlug}` segment (the host's mapping; by default the space slug)
     * @param string $name display name
     * @param string|null $icon UX icon name such as `tabler:book`; null for the default icon
     * @param DateTimeImmutable $publishedAt when the space was published
     */
    public function __construct(
        public string $slug,
        public string $name,
        public ?string $icon,
        public DateTimeImmutable $publishedAt,
    ) {
    }
}
