<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use InvalidArgumentException;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;

use function strlen;

/**
 * 2.3 (`published_spaces`): the owner whose published spaces a public read may see — one tenant (a team, an
 * organization) or one person. Every public read takes one, and nothing of another owner is ever read: another owner's
 * space is never listed, and its pages answer as missing (404), never as forbidden.
 *
 * The owner id is compared byte for byte with the stored one (no case folding, no trimming).
 */
final readonly class WikiPublishedScope
{
    /**
     * @param WikiSpaceOwnerScope $ownerScopeType owner kind of the spaces (team or user)
     * @param string $ownerScopeId owner id, exactly as stored (1 to 64 bytes)
     *
     * @throws InvalidArgumentException when the owner id is empty or longer than the column
     */
    public function __construct(
        public WikiSpaceOwnerScope $ownerScopeType,
        public string $ownerScopeId,
    ) {
        if ($ownerScopeId === '' || strlen($ownerScopeId) > 64) {
            throw new InvalidArgumentException('Invalid published scope: the owner id has 1 to 64 bytes.');
        }
    }
}
