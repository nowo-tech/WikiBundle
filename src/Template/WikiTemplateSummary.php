<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

/**
 * 2.19 (WK-TEMPLATES): a page template as a picker or a list shows it, without its body. A space template (a row of
 * `<prefix>_page_templates`) has its UUID as `key`; a host template (from a {@see WikiTemplateProviderInterface}) has
 * `host:<key>`. Titles and descriptions are plain text: escape them when you print them.
 */
final readonly class WikiTemplateSummary
{
    /** {@see self::$source} of a template stored in the space. */
    public const SOURCE_SPACE = 'space';

    /** {@see self::$source} of a template a host provider supplies from code. */
    public const SOURCE_HOST = 'host';

    /** Prefix of the {@see self::$key} of a host template. */
    public const HOST_PREFIX = 'host:';

    /**
     * @param string $key `<uuid>` (space) or `host:<key>` (host)
     * @param string $source {@see self::SOURCE_SPACE} or {@see self::SOURCE_HOST}
     * @param string $title the template's title (it may hold placeholders)
     * @param string|null $icon the page icon the new page gets (`page_icon` format), or null
     * @param string|null $purpose the template's purpose key (`postmortem`, `runbook`…), or null
     * @param string|null $description a short description (host templates), or null
     * @param int|null $version the optimistic version (space templates only)
     * @param string|null $updatedAt the last change, ISO 8601 (space templates only)
     */
    public function __construct(
        public string $key,
        public string $source,
        public string $title,
        public ?string $icon = null,
        public ?string $purpose = null,
        public ?string $description = null,
        public ?int $version = null,
        public ?string $updatedAt = null,
    ) {
    }

    /** Whether it is a host template. */
    public function isHost(): bool
    {
        return $this->source === self::SOURCE_HOST;
    }
}
