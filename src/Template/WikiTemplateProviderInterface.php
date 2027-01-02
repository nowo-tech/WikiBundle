<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

/**
 * 2.19 (WK-TEMPLATES): host templates from code (tag `nowo_wiki.template_provider`, autoconfigured), per space and
 * locale, e.g. an organisation's "Postmortem" (`host:postmortem`, purpose `postmortem`). The wiki calls every provider
 * on each picker render and on each createFromTemplate() (the key is looked up again for that space: a key shown in one
 * tenant cannot be used in another), and only for a person already allowed to use templates in the space.
 *
 * Stateless and cheap: keep nothing between calls (FrankenPHP worker mode); the wiki caches nothing.
 */
interface WikiTemplateProviderInterface
{
    /** The tag of the providers. */
    public const TAG = 'nowo_wiki.template_provider';

    /**
     * @return iterable<WikiTemplateDefinition> the templates of that space for that person and locale
     */
    public function templates(WikiTemplateScope $scope): iterable;
}
