<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;

/**
 * 2.19: the page a template gives ({@see WikiTemplates::prepare()}): rendered, not written.
 *
 * @internal
 */
final readonly class WikiPreparedPage
{
    /**
     * @param string $key the template key (`<uuid>` or `host:<key>`)
     * @param string $content the body in the space's format
     * @param string $format `markdown` or `html` ({@see WikiPageRevision})
     */
    public function __construct(
        public WikiSpace $space,
        public string $key,
        public string $title,
        public string $content,
        public string $format,
        public ?string $icon,
    ) {
    }
}
