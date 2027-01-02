<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use RuntimeException;

/**
 * 2.19 (WK-TEMPLATES): the space already holds `templates.max_per_space` templates (422 `limit_reached`).
 */
final class WikiTemplateLimitException extends RuntimeException implements WikiTemplateException
{
    public const CODE = 'limit_reached';

    public function __construct(public readonly int $limit)
    {
        parent::__construct('The space holds the most templates allowed.');
    }
}
