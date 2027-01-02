<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

/**
 * 2.19 (WK-TEMPLATES, `templates.placeholder_resolver`): the host's own `{{placeholders}}` (after the built-ins and
 * the caller's variables), e.g. `{{issue.title}}` or `{{project}}`. Called at most once per distinct name and render.
 *
 * Return null for a name you do not know (the placeholder stays as it is written) and '' for a value the person may not
 * see or that is empty (it renders as nothing; an issue of another project resolves to ''). The value is plain text:
 * the wiki escapes it for Markdown. A resolver that throws leaves that placeholder as written (one warning is logged,
 * with the name only); the page is still created. Stateless (FrankenPHP worker mode).
 */
interface WikiTemplatePlaceholderResolverInterface
{
    public function resolve(string $name, WikiTemplateContext $ctx): ?string;
}
