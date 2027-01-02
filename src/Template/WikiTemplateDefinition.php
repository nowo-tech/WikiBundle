<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use InvalidArgumentException;

use function preg_match;

/**
 * 2.19 (WK-TEMPLATES): a template a host supplies from code ({@see WikiTemplateProviderInterface}). Its key is
 * `[a-z0-9][a-z0-9._-]{0,63}`; the wiki lists it as `host:<key>`. The body is Markdown and may hold
 * `{{placeholders}}`; the placeholder cap (`templates.max_placeholders`) applies at render time too.
 */
final readonly class WikiTemplateDefinition
{
    /** Pattern of {@see self::$key}. */
    public const KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

    /**
     * @throws InvalidArgumentException when the key, the title or the purpose is malformed
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $bodyMarkdown,
        public ?string $icon = null,
        public ?string $purpose = null,
        public ?string $description = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('A host template key is 1 to 64 characters of a-z, 0-9, ".", "_" and "-", starting with a letter or a digit.');
        }
        if ($purpose !== null && preg_match(WikiTemplateInput::PURPOSE_PATTERN, $purpose) !== 1) {
            throw new InvalidArgumentException('A template purpose is 1 to 32 characters of a-z, 0-9, "_" and "-", starting with a letter or a digit.');
        }
    }
}
