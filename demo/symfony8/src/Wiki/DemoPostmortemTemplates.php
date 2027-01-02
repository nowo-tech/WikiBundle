<?php

declare(strict_types=1);

namespace App\Wiki;

use Nowo\WikiBundle\Template\WikiTemplateDefinition;
use Nowo\WikiBundle\Template\WikiTemplateProviderInterface;
use Nowo\WikiBundle\Template\WikiTemplateScope;

/**
 * 2.19 demo: the host's postmortem template (key `host:postmortem`, purpose `postmortem`), as Beacon moves its built-in
 * postmortem to a provider. The incident facts come from the caller's variables (`incident.*`).
 */
final class DemoPostmortemTemplates implements WikiTemplateProviderInterface
{
    public function templates(WikiTemplateScope $scope): iterable
    {
        yield new WikiTemplateDefinition(
            'postmortem',
            'Postmortem: {{incident.title}}',
            <<<'MD'
                ## Summary

                {{incident.title}} ({{incident.id}}), written by {{author}} on {{date}} in {{space}}.

                ## Timeline

                - {{datetime}}: the postmortem was opened.

                ## Root cause

                ## Actions

                - [ ] Follow-up
                MD,
            'bi:exclamation-triangle',
            'postmortem',
            'After an incident: summary, timeline, root cause, actions.',
        );
    }
}
