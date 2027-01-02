<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use DateTimeImmutable;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.19 (WK-TEMPLATES): what a {@see WikiTemplatePlaceholderResolverInterface} gets for one placeholder: the space, the
 * person creating the page, the locale, the kit's clock, the caller's variables and the template key.
 */
final readonly class WikiTemplateContext
{
    /**
     * @param array<string, string> $variables the variables the caller of createFromTemplate() passed
     */
    public function __construct(
        public string $spaceId,
        public string $spaceName,
        public WikiUserRef $actor,
        public string $actorLabel,
        public string $locale,
        public DateTimeImmutable $now,
        public array $variables,
        public string $templateKey,
    ) {
    }
}
