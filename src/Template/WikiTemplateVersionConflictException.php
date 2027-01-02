<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use RuntimeException;

/**
 * 2.19 (WK-TEMPLATES): the template changed since the version the caller read (409).
 */
final class WikiTemplateVersionConflictException extends RuntimeException implements WikiTemplateException
{
    public const CODE = 'version_conflict';

    public function __construct(public readonly int $currentVersion)
    {
        parent::__construct('The template changed meanwhile.');
    }
}
