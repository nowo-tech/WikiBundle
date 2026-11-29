<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use LogicException;

use function preg_last_error_msg;
use function sprintf;

/**
 * 2.3 (audit ZEM-v2-M1): the private wiki's mounts cannot be found, so references into it could not be scrubbed from
 * public pages. Published spaces fail closed: the cache warm and every public render refuse instead of showing
 * unscrubbed content. Mount the private wiki routes under a path with fixed text.
 */
final class WikiPrivatePathsException extends LogicException
{
    public static function noFixedText(string $route, string $path): self
    {
        return new self(sprintf('published_spaces: the private wiki route "%s" (path "%s") has no fixed text before {spaceSlug}, so links to it cannot be recognised in public pages. Mount the wiki routes under a fixed prefix.', $route, $path));
    }

    /** Audit ZEM-v3-L1: a scrubbing regex failed (a PCRE limit): the public answer is refused, never left unscrubbed. */
    public static function regexFailed(): self
    {
        return new self('published_spaces: a regular expression failed while removing private wiki links (PCRE limit: ' . preg_last_error_msg() . '); the public content is not shown unscrubbed.');
    }

    public static function noPrivateRoutes(): self
    {
        return new self('published_spaces: no private wiki or API route was found in the router, so links into the private wiki cannot be recognised in public pages. Load the nowo_wiki routes (or turn published_spaces off).');
    }
}
