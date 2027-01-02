<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.19 (WK-TEMPLATES): what a {@see WikiTemplateProviderInterface} is asked for: the space, the person (already
 * allowed to use templates in it) and the locale of the request.
 */
final readonly class WikiTemplateScope
{
    public function __construct(
        public WikiSpaceSnapshot $space,
        public WikiUserRef $viewer,
        public string $locale,
    ) {
    }
}
