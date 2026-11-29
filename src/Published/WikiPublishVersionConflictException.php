<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use RuntimeException;

use function sprintf;

/**
 * 2.3: optimistic lock of a page's publication: it changed since the caller read it. Nothing was written; read it again
 * and decide. Not a lock conflict: an API answers 409 without `Retry-After`.
 */
final class WikiPublishVersionConflictException extends RuntimeException
{
    public function __construct(public readonly int $expected, public readonly int $actual)
    {
        parent::__construct(sprintf('The page publication changed meanwhile (version %d, expected %d).', $actual, $expected));
    }
}
