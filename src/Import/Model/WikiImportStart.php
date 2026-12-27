<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\Import\WikiImportRules;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15 (Beacon spec 325): what starts (or resumes) an import session: {@see WikiImportInterface::begin()}.
 */
final readonly class WikiImportStart
{
    /** The label kept: plain text, at most 120 characters (recorded as the actor label of the revisions). */
    public ?string $label;

    /**
     * @param string $spaceId The space the pages go into (exactly its id); its owner scope is the tenant
     * @param string $source The source system, a slug (`clickup`)
     * @param WikiUserRef|null $actor The host user who runs it; null for a console job. Asked of the policy port; the
     *                                author of pages that name no author
     * @param string|null $sessionKey The host's resume key (`^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`): the same key resumes the
     *                                same session (and its report); null for a new random one
     * @param string|null $label An optional label of the session (e.g. "ClickUp import"), plain text
     *
     * @throws WikiImportException `invalid_source` or `invalid_session`
     */
    public function __construct(
        public string $spaceId,
        public string $source,
        public ?WikiUserRef $actor = null,
        public ?string $sessionKey = null,
        ?string $label = null,
    ) {
        if (!WikiImportRules::isSource($source)) {
            throw new WikiImportException(WikiImportException::INVALID_SOURCE);
        }
        if ($sessionKey !== null && !WikiImportRules::isSessionKey($sessionKey)) {
            throw new WikiImportException(WikiImportException::INVALID_SESSION);
        }
        $this->label = WikiImportRules::plain($label, WikiImportRules::MAX_NAME);
    }
}
