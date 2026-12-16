<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.12.0: the default {@see WikiPersonCardProviderInterface}: no person card for anyone (the person preview answers the
 * neutral 404). Stateless.
 */
final readonly class NullWikiPersonCardProvider implements WikiPersonCardProviderInterface
{
    public function card(WikiUserRef $viewer, string $handle, WikiSpaceSnapshot $space): ?WikiPersonCard
    {
        return null;
    }
}
