<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15 (Beacon spec 325): an open import session, answered by
 * {@see WikiImportInterface::begin()} and passed back to every later call. It holds no
 * authority of its own: every call asks the policy port and reads the space again.
 */
final readonly class WikiImportSession
{
    /**
     * @param string $sessionKey The session's key (the host's resume key, or a random uuid)
     * @param string $spaceId The space imported into
     * @param string $source The source system
     * @param WikiUserRef|null $actor The host user who runs it; null for a console job
     * @param string|null $label The session's label
     */
    public function __construct(
        public string $sessionKey,
        public string $spaceId,
        public string $source,
        public ?WikiUserRef $actor = null,
        public ?string $label = null,
    ) {
    }
}
