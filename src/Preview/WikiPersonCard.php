<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

/**
 * 2.12.0: the person card a host's {@see WikiPersonCardProviderInterface} gives for a mention. Plain values only: the
 * bundle cleans them ({@see WikiPersonCards::clean()}) before they leave the server, and the browser writes them as
 * text, never as HTML.
 */
final readonly class WikiPersonCard
{
    /**
     * @param string $name the person's display name
     * @param string|null $subtitle one line under the name (a job title, a team), or null
     * @param string|null $avatarUrl the picture's URL (`https:` or a path of this site; anything else is dropped)
     * @param string|null $url the profile's URL (`https:` or a path of this site; anything else is dropped)
     */
    public function __construct(
        public string $name,
        public ?string $subtitle = null,
        public ?string $avatarUrl = null,
        public ?string $url = null,
    ) {
    }
}
