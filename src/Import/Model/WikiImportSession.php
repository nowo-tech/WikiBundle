<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\Import\WikiImportRules;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15 (Beacon spec 325): an open import session, answered by
 * {@see WikiImportInterface::begin()} and passed back to every later call. It holds no
 * authority of its own: every call asks the policy port and reads the space again. Its values are checked again when
 * it is built (audit ZQS-L7): a session a host builds or changes itself is held to the rules of
 * {@see WikiImportStart}.
 */
final readonly class WikiImportSession
{
    /**
     * @param string $sessionKey The session's key (the host's resume key, or a random uuid)
     * @param string $spaceId The space imported into
     * @param string $source The source system
     * @param WikiUserRef|null $actor The host user who runs it; null for a console job
     * @param string|null $label The session's label (plain text, at most 120 characters)
     *
     * @throws WikiImportException `invalid_source`, `invalid_session` or `invalid_name` (a label that is not plain text)
     */
    public function __construct(
        public string $sessionKey,
        public string $spaceId,
        public string $source,
        public ?WikiUserRef $actor = null,
        public ?string $label = null,
    ) {
        if (!WikiImportRules::isSource($source)) {
            throw new WikiImportException(WikiImportException::INVALID_SOURCE);
        }
        if (!WikiImportRules::isSessionKey($sessionKey)) {
            throw new WikiImportException(WikiImportException::INVALID_SESSION);
        }
        if ($label !== null && WikiImportRules::plain($label, WikiImportRules::MAX_NAME) !== $label) {
            throw new WikiImportException(WikiImportException::INVALID_NAME);
        }
    }
}
