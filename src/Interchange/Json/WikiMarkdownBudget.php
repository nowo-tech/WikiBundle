<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

use Nowo\WikiBundle\Interchange\WikiInterchangeException;

use function sprintf;

/**
 * 2.11.0 (audit ZKU-L-1): the bytes of Markdown held by one document being written, across every nesting level at once.
 * Each level adds what it builds and releases it when it returns it to its parent (which adds it again, with its
 * indentation); the writer stops as soon as the total passes the limit, so neither the output nor the memory spent
 * building it can grow far past `max_document_bytes`. One instance per document (never a service).
 */
final class WikiMarkdownBudget
{
    private int $live = 0;

    /**
     * @param int $maxBytes most bytes of Markdown a document may take
     */
    public function __construct(
        public readonly int $maxBytes,
    ) {
    }

    /**
     * @throws WikiInterchangeException when the document is now over the limit
     */
    public function add(int $bytes): void
    {
        // @igor-ignore - Not shared worker service state (one per document).
        $this->live += $bytes;
        if ($this->live > $this->maxBytes) {
            throw new WikiInterchangeException(sprintf('The document exceeds the limit of %d bytes once converted.', $this->maxBytes));
        }
    }

    /**
     * Refuses a part of the given size before it is written (audit ZKU-v-2), when it alone would pass the limit.
     *
     * @throws WikiInterchangeException when it would
     */
    public function assertFits(int $bytes): void
    {
        if ($this->live + $bytes > $this->maxBytes) {
            throw new WikiInterchangeException(sprintf('The document exceeds the limit of %d bytes once converted.', $this->maxBytes));
        }
    }

    public function release(int $bytes): void
    {
        // @igor-ignore - Not shared worker service state (one per document).
        $this->live -= $bytes;
    }
}
