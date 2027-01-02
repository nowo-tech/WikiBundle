<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use function mb_strlen;
use function preg_match;
use function trim;

/**
 * 2.19 (WK-TEMPLATES): what createTemplate() / updateTemplate() write. The constructor checks the shape (a title of 1
 * to 255 characters without control characters, a purpose `[a-z0-9][a-z0-9_-]{0,31}`); the service checks what depends
 * on the configuration (the icon's format, `templates.max_body_bytes`, `templates.max_placeholders`). Each refusal is a
 * {@see WikiTemplateInvalidException} naming the field.
 */
final readonly class WikiTemplateInput
{
    /** Pattern of {@see self::$purpose}. */
    public const PURPOSE_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,31}$/';

    /** Longest title, in characters. */
    public const MAX_TITLE = 255;

    public string $title;

    /**
     * @throws WikiTemplateInvalidException when the title or the purpose is malformed
     */
    public function __construct(
        string $title,
        public string $bodyMarkdown,
        public ?string $icon = null,
        public ?string $purpose = null,
    ) {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $title) !== 0) {
            throw new WikiTemplateInvalidException('title');
        }
        if ($purpose !== null && preg_match(self::PURPOSE_PATTERN, $purpose) !== 1) {
            throw new WikiTemplateInvalidException('purpose');
        }
        if (preg_match('//u', $bodyMarkdown) !== 1) {
            throw new WikiTemplateInvalidException('body');
        }
        $this->title = $title;
    }
}
