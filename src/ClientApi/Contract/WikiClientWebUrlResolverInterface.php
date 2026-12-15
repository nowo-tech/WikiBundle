<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Contract;

use Nowo\WikiBundle\ClientApi\Model\WikiClientWebUrlTarget;
use Nowo\WikiBundle\ClientApi\NullWikiClientWebUrlResolver;

/**
 * 2.10.0 (client API v1, "Open in the browser"): the absolute web URL of a wiki, a page, a comment thread or a comment,
 * returned by the client API as `web_url`. The web pages belong to the application (its routes, its tenant paths), so
 * it builds the URL; the default ({@see NullWikiClientWebUrlResolver}) answers null, and `web_url` is then `null` (the
 * field is always present).
 *
 * - The bundle asks only for items the reader may open in the request's context; the page behind the URL must still
 *   check access when it is opened.
 * - Only an absolute `https:` or `http:` URL with a host, at most 2048 bytes, is kept; anything else, or an exception
 *   (logged by class name only), gives null.
 * - Called once per item of a response: build the URL from the target (a router call), never with a query. Keep no
 *   per-request state (FrankenPHP worker mode).
 */
interface WikiClientWebUrlResolverInterface
{
    public function urlFor(WikiClientWebUrlTarget $target): ?string;
}
