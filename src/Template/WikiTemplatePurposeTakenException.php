<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use RuntimeException;

/**
 * 2.19 (WK-TEMPLATES): another template of the space has that purpose (409).
 */
final class WikiTemplatePurposeTakenException extends RuntimeException implements WikiTemplateException
{
    public const CODE = 'purpose_taken';

    public function __construct()
    {
        parent::__construct('Another template of the space has this purpose.');
    }
}
