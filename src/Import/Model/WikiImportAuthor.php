<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportRules;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15 (Beacon spec 325): the author of an imported page — a mapped host user (the revision's author), or a guest: a
 * person of the source without an account here. A guest revision has no author; its display name and the source are
 * kept as the revision's actor label ("Ana Pérez (clickup)", channel `cli`), as for any other write without a user.
 */
final readonly class WikiImportAuthor
{
    private function __construct(
        public ?WikiUserRef $user,
        public ?string $guestExternalId,
        public ?string $guestDisplayName,
    ) {
    }

    /**
     * A mapped user.
     *
     * @param WikiUserRef $user The host user
     */
    public static function user(WikiUserRef $user): self
    {
        return new self($user, null, null);
    }

    /**
     * A guest author.
     *
     * @param string $externalId The person's id in the source
     * @param string $displayName The name shown (plain text, at most 120 characters)
     *
     * @throws WikiImportException `invalid_external_id` / `invalid_name`
     */
    public static function guest(string $externalId, string $displayName): self
    {
        if (!WikiImportRules::isExternalId($externalId)) {
            throw new WikiImportException(WikiImportException::INVALID_EXTERNAL_ID);
        }
        $name = WikiImportRules::plain($displayName, WikiImportRules::MAX_NAME) ?? throw new WikiImportException(WikiImportException::INVALID_NAME);

        return new self(null, $externalId, $name);
    }

    /**
     * Whether the author is a guest.
     */
    public function isGuest(): bool
    {
        return !$this->user instanceof WikiUserRef;
    }
}
