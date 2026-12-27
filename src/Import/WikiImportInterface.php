<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use Nowo\WikiBundle\Event\WikiImportFinishedEvent;
use Nowo\WikiBundle\Import\Model\WikiImportFile;
use Nowo\WikiBundle\Import\Model\WikiImportFileResult;
use Nowo\WikiBundle\Import\Model\WikiImportPage;
use Nowo\WikiBundle\Import\Model\WikiImportPageRef;
use Nowo\WikiBundle\Import\Model\WikiImportPageResult;
use Nowo\WikiBundle\Import\Model\WikiImportReport;
use Nowo\WikiBundle\Import\Model\WikiImportSession;
use Nowo\WikiBundle\Import\Model\WikiImportStart;

/**
 * 2.15 (Beacon spec 325, D-20261225-11): the host-side port that imports pages of an external system (ClickUp Docs,
 * …) into one wiki space. No HTTP route and no MCP tool: the host calls it from its own job, page by page. Modelled on
 * ChatKit's `ChatImportInterface` (spec 011):
 *
 * - every upsert is idempotent by `(space, source, external id)` (the `<prefix>_import_refs` table), so a crashed
 *   import resumes where it stopped and a re-run updates what changed;
 * - importing has no side effect: no `nowo_wiki.page.saved` / `page.created` / `attachment.uploaded` event (so no host
 *   notification, activity entry or mail), one {@see WikiImportFinishedEvent} at finish();
 *   the search text of each revision is written as for any save, the backlink index at finish();
 * - every call asks {@see WikiImportPolicyInterface} first (deny by default) and reads the space again: a space of
 *   another tenant, archived, in the trash or creator-only for someone else is refused;
 * - the Markdown is untrusted: the same normalisation, renderer and sanitiser as a page saved in the wiki.
 *
 * Off (`import_api.enabled: false`) every call throws `import_disabled`.
 */
interface WikiImportInterface
{
    /**
     * Starts a session in a space, or resumes the one with the same session key.
     *
     * @param WikiImportStart $start The space, source, actor and optional session key
     *
     * @throws WikiImportException `import_disabled`, `import_forbidden`, `space_not_found`, `space_read_only`
     */
    public function begin(WikiImportStart $start): WikiImportSession;

    /**
     * Creates the page of an external id, or appends a revision to the page it was imported as when the source page is
     * newer, or when its `updatedAt` is equal (or missing) and the title and body are none of the imports seen since the
     * source time last moved forward (a pass that rewrites links or file URLs is stored once; a raw-then-rewrite run
     * repeated on an unchanged source writes nothing, so an edit made in the wiki survives it). An older
     * `updatedAt` writes nothing. Places it under its parent when that parent is imported already and the place is
     * allowed (no cycle, within `tree.max_depth`); otherwise at the top level until finish(). Moves a page only when the
     * source's placement changed. A mapped page archived or trashed in the wiki is left as it is (`skipped`).
     *
     * @param WikiImportSession $session The session begin() answered
     * @param WikiImportPage $page The source page
     *
     * @throws WikiImportException `import_disabled`, `import_forbidden`, `space_not_found`, `space_read_only`,
     *                             `conflict`
     */
    public function upsertPage(WikiImportSession $session, WikiImportPage $page): WikiImportPageResult;

    /**
     * Stores a file of an imported page through the wiki's attachments (same size, quota, type and scanner rules as an
     * upload); idempotent by the file's external id.
     *
     * @param WikiImportSession $session The session begin() answered
     * @param WikiImportFile $file The file
     *
     * @throws WikiImportException `import_disabled`, `import_forbidden`, `space_not_found`, `space_read_only`,
     *                             `attachments_disabled`, `invalid_path`, `unknown_page`, `file_rejected`, `conflict`
     */
    public function attachFile(WikiImportSession $session, WikiImportFile $file): WikiImportFileResult;

    /**
     * Places the pages whose parent arrived after them, indexes the backlinks of the session's pages, dispatches
     * {@see WikiImportFinishedEvent} and answers the session's report. May be called again
     * (a later call places what a later session brought).
     *
     * @param WikiImportSession $session The session begin() answered
     *
     * @throws WikiImportException `import_disabled`, `import_forbidden`, `space_not_found`, `space_read_only`,
     *                             `conflict`
     */
    public function finish(WikiImportSession $session): WikiImportReport;

    /**
     * The wiki page an external id of the session's source was imported as in the session's space; null when none, when
     * it was deleted for good, or when it is archived or in the trash (not a link target).
     *
     * @param WikiImportSession $session The session begin() answered
     * @param string $externalId The page's id in the source
     *
     * @throws WikiImportException `import_disabled`, `import_forbidden`, `space_not_found`
     */
    public function resolve(WikiImportSession $session, string $externalId): ?WikiImportPageRef;
}
