<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Api\Value;

use Nowo\WikiBundle\Api\Serializer\WikiApiSerializer;
use Nowo\WikiBundle\Trash\WikiTrashBatch;

/**
 * 2.4 (Beacon spec 274 block C): a batch of a wiki's trash as the REST API answers it — `POST …/pages/{page}/trash`,
 * `POST …/trash/{batchId}/restore` and `GET …/trash`. Never who deleted it (a person's id is not part of the API's
 * answers); dates are Unix milliseconds as everywhere in the API; never a purge (permanent deletion is for people, in the host's UI).
 */
final readonly class WikiApiTrashEntry
{
    public function __construct(
        public string $wikiSlug,
        public WikiTrashBatch $batch,
    ) {
    }

    /**
     * @return array{batch_id: string, kind: string, wiki: string, page: string|null, title: string, pages: int, trashed_at: int, purge_on: int}
     */
    public function toArray(): array
    {
        return [
            'batch_id'   => $this->batch->batchId,
            'kind'       => $this->batch->kind->value,
            'wiki'       => $this->wikiSlug,
            'page'       => $this->batch->rootPageId,
            'title'      => $this->batch->title,
            'pages'      => $this->batch->pageCount,
            'trashed_at' => (int) WikiApiSerializer::ms($this->batch->trashedAt),
            'purge_on'   => (int) WikiApiSerializer::ms($this->batch->purgeOn),
        ];
    }
}
