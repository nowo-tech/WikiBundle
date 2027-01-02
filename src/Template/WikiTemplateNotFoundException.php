<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use RuntimeException;

/**
 * 2.19 (WK-TEMPLATES): a template (or a space) that is missing, of another space, purged, or that the person may not
 * use or manage. One type and one message for every case, so the answer never tells them apart (404).
 */
final class WikiTemplateNotFoundException extends RuntimeException implements WikiTemplateException
{
    public function __construct()
    {
        parent::__construct('Template not found.');
    }
}
