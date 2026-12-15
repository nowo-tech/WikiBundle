<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use Nowo\WikiBundle\ClientApi\Contract\WikiClientWebUrlResolverInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientWebUrlTarget;

/**
 * 2.10.0 (client API v1): the default web URL resolver — no web URL, so every `web_url` is `null`.
 */
final readonly class NullWikiClientWebUrlResolver implements WikiClientWebUrlResolverInterface
{
    public function urlFor(WikiClientWebUrlTarget $target): ?string
    {
        return null;
    }
}
