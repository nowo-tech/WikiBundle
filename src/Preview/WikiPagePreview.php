<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * 2.12.0: what the hover preview of a page shows ({@see WikiPagePreviewService}): its title, the name of its space, an
 * excerpt of the text the reader's own render shows and when it was last edited. Built only for a reader of the page.
 */
final readonly class WikiPagePreview
{
    /**
     * @param string $id the page id
     * @param string $title the page title (format characters removed)
     * @param string $space the name of the page's space (format characters removed)
     * @param string $excerpt plain text of the reader's render, at most the configured length (an ellipsis marks a cut)
     * @param DateTimeImmutable $updatedAt when the page was last edited
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $space,
        public string $excerpt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * The JSON answer of the preview endpoint.
     *
     * @return array{id: string, title: string, space: string, excerpt: string, updated_at: string}
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'title'      => $this->title,
            'space'      => $this->space,
            'excerpt'    => $this->excerpt,
            'updated_at' => $this->updatedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
