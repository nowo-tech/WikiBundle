<?php

declare(strict_types=1);

namespace App\Wiki;

use Nowo\WikiBundle\Preview\WikiPersonCard;
use Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.12 demo: the person card of the hover preview for the demo's one mention (@demo); nobody else is known.
 */
final readonly class DemoPersonCards implements WikiPersonCardProviderInterface
{
    public function card(WikiUserRef $viewer, string $handle, WikiSpaceSnapshot $space): ?WikiPersonCard
    {
        return $handle === 'demo' ? new WikiPersonCard('Demo User', 'Wiki maintainer', null, '/tools/wiki') : null;
    }
}
