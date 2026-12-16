<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.12.0: the person card of a mention (`@handle`) for the hover preview, filled by the host (public port, SemVer;
 * REQ-ARCH-001 rule 3: framework-free arguments). The host applies its own rule of who may see whom (a contacts
 * rule, the same organisation, …) and answers null when the viewer may not see that person, or when the handle is
 * unknown: both read as the same neutral 404, so the endpoint never tells a hidden person from a missing one.
 *
 * The default, {@see NullWikiPersonCardProvider}, answers null for everyone. A host aliases the interface:
 *
 *     services:
 *         Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface: '@App\Wiki\ContactPersonCards'
 *
 * Keep no state between calls and cache nothing across requests (FrankenPHP worker mode without kernel reset: the same
 * instance answers every viewer).
 */
interface WikiPersonCardProviderInterface
{
    /**
     * @param WikiUserRef $viewer the person hovering the mention
     * @param string $handle the mention's handle, without `@` (letters, digits, `.`, `_`, `-`; at most 64 characters)
     * @param WikiSpaceSnapshot $space the wiki the mention was shown in
     *
     * @return WikiPersonCard|null the card, or null when the viewer may not see that person or the handle is unknown
     */
    public function card(WikiUserRef $viewer, string $handle, WikiSpaceSnapshot $space): ?WikiPersonCard;
}
