<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use InvalidArgumentException;

/**
 * 2.19 (WK-TEMPLATES): a template input refused (422), naming the field: `title`, `icon`, `body`, `purpose`, or
 * `placeholders` (`too_many_placeholders`: more than `templates.max_placeholders` in title and body).
 */
final class WikiTemplateInvalidException extends InvalidArgumentException implements WikiTemplateException
{
    /** {@see self::$field} of a template with more placeholders than allowed. */
    public const TOO_MANY_PLACEHOLDERS = 'placeholders';

    public function __construct(public readonly string $field)
    {
        parent::__construct($field === self::TOO_MANY_PLACEHOLDERS ? 'too_many_placeholders' : 'The template field "' . $field . '" is not valid.');
    }
}
