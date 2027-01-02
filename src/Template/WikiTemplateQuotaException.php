<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use RuntimeException;

/**
 * 2.19 (WK-TEMPLATES): the host's quota (`nowo_wiki.quota.check`, action `page_create`) refused the page a template
 * would create (422); the message is the host's reason (plain text). Nothing was written.
 */
final class WikiTemplateQuotaException extends RuntimeException implements WikiTemplateException
{
    public const CODE = 'quota';
}
