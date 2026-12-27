<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\Import\WikiImportRules;

/**
 * 2.15 (Beacon spec 325): one file of a source page: {@see WikiImportInterface::attachFile()}.
 * The bytes are a local file the host downloaded; they go through the wiki's attachment rules (size, space quota, type
 * allow-list, content type, scanner) exactly as an upload.
 */
final readonly class WikiImportFile
{
    /**
     * @param string $externalId The file's id in the source (idempotency key, per space and source)
     * @param string $pageExternalId The source id of the page it belongs to (imported before)
     * @param string $path A local regular file with the bytes: trusted host input (your job downloaded it; never a path
     *                     or URL taken from the source), no stream URL (`://`); the host removes it afterwards
     * @param string $fileName The file name shown (sanitised as an upload's)
     *
     * @throws WikiImportException `invalid_external_id`
     */
    public function __construct(
        public string $externalId,
        public string $pageExternalId,
        public string $path,
        public string $fileName,
    ) {
        if (!WikiImportRules::isExternalId($externalId) || !WikiImportRules::isExternalId($pageExternalId)) {
            throw new WikiImportException(WikiImportException::INVALID_EXTERNAL_ID);
        }
    }
}
