<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Dto;

use Nowo\WikiBundle\Form\WikiTemplateType;

/**
 * 2.19 (`templates.enabled`): the payload of the new / edit template form ({@see WikiTemplateType}).
 */
final class WikiTemplateFormData
{
    /**
     * @param string $title the template's title (may hold placeholders)
     * @param string $bodyMarkdown the Markdown body (placeholders unresolved)
     * @param string|null $icon the page icon the new pages get (`page_icon` format), or null
     * @param string|null $purpose the optional key of the template in its space (`postmortem`, `runbook`, …)
     * @param int $version the version the edit form was opened on (the optimistic check)
     */
    public function __construct(
        public string $title = '',
        public string $bodyMarkdown = '',
        public ?string $icon = null,
        public ?string $purpose = null,
        public int $version = 1,
    ) {
    }
}
