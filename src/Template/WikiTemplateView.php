<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

/**
 * 2.19 (WK-TEMPLATES): a template with its raw Markdown body (placeholders not resolved), for the people who manage
 * the space's templates ({@see WikiTemplatesInterface::template()}).
 */
final readonly class WikiTemplateView
{
    public function __construct(
        public WikiTemplateSummary $summary,
        public string $bodyMarkdown,
    ) {
    }
}
