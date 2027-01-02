<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Nowo\WikiBundle\Published\WikiPagePublicationEvent;
use Nowo\WikiBundle\Service\WikiPageArchivedEvent;
use Nowo\WikiBundle\Service\WikiPageSavedEvent;

/**
 * Wiki bundle event names. Every event is dispatched after the change is flushed, except {@see self::QUOTA_CHECK}
 * (1.21), dispatched before the write so a listener can refuse it, and {@see self::SEARCH_KIT_SPACES} (1.46), a read.
 */
final class WikiEvents
{
    /** {@see WikiPageSavedEvent}: a revision was saved (also after create and restore). */
    public const PAGE_SAVED = 'nowo_wiki.page.saved';

    /** {@see WikiPageArchivedEvent}. */
    public const PAGE_ARCHIVED = 'nowo_wiki.page.archived';

    /** {@see WikiPageCreatedEvent} (1.9). */
    public const PAGE_CREATED = 'nowo_wiki.page.created';

    /** {@see WikiPageUnarchivedEvent} (1.9). */
    public const PAGE_UNARCHIVED = 'nowo_wiki.page.unarchived';

    /** {@see WikiPageRestoredEvent} (1.9). */
    public const PAGE_RESTORED = 'nowo_wiki.page.restored';

    /** {@see WikiPageLinkEvent}: a page was linked to a host object (1.9). */
    public const PAGE_LINKED = 'nowo_wiki.page.linked';

    /** {@see WikiPageLinkEvent}: a page was unlinked from a host object (1.9). */
    public const PAGE_UNLINKED = 'nowo_wiki.page.unlinked';

    /** {@see WikiPageMovedEvent}: a page was moved in the page tree (1.14). */
    public const PAGE_MOVED = 'nowo_wiki.page.moved';

    /** {@see WikiPageDuplicatedEvent}: the tree menu's Duplicate wrote a copy of a page (1.41). */
    public const PAGE_DUPLICATED = 'nowo_wiki.page.duplicated';

    /**
     * {@see WikiTrashEvent}: a page and its sub-pages were moved to the trash (1.14); 2.4: also a space
     * (`WikiTrashEvent::$kind` is `space`).
     */
    public const PAGE_TRASHED = 'nowo_wiki.page.trashed';

    /** {@see WikiTrashEvent}: a deletion was restored from the trash (1.14); 2.4: a page batch or a space (`$kind`). */
    public const TRASH_RESTORED = 'nowo_wiki.trash.restored';

    /**
     * {@see WikiTrashEvent}: a deletion was purged for good (1.14; by a user or the retention); 2.4: a page batch or a
     * space (`$kind`).
     */
    public const TRASH_PURGED = 'nowo_wiki.trash.purged';

    /**
     * 2.4: {@see WikiTrashRestoreCheckEvent}: a batch (page or space) is about to be restored; a listener may refuse it
     * (plan limits).
     */
    public const TRASH_RESTORE_CHECK = 'nowo_wiki.trash.restore_check';

    /**
     * {@see WikiPageFilesPurgedEvent}: the files the purged pages referred to, for the host to delete from its storage
     * (1.20, only with `page_files.purge_event`).
     */
    public const PAGE_FILES_PURGED = 'nowo_wiki.page.files_purged';

    /** {@see WikiAttachmentEvent}: an attachment was uploaded (1.9). */
    public const ATTACHMENT_UPLOADED = 'nowo_wiki.attachment.uploaded';

    /**
     * {@see WikiQuotaCheckEvent}: BEFORE a metered write (new page, unarchive, trash restore, import, attachment upload);
     * a listener may refuse it (1.21).
     */
    public const QUOTA_CHECK = 'nowo_wiki.quota.check';

    /** {@see WikiEditorOptionsEvent}: before the page editor is built (1.9). */
    public const EDITOR_OPTIONS = 'nowo_wiki.editor.options';

    /** {@see WikiAttachmentEvent}: an attachment was deleted (1.9). */
    public const ATTACHMENT_DELETED = 'nowo_wiki.attachment.deleted';

    /** 1.16: a thread was started (inline or page-level). {@see WikiCommentEvent} */
    public const COMMENT_CREATED = 'nowo_wiki.comment.created';

    /** 1.16: a reply was added to a thread. {@see WikiCommentEvent} */
    public const COMMENT_REPLIED = 'nowo_wiki.comment.replied';

    /** 1.16: a comment body was edited. {@see WikiCommentEvent} */
    public const COMMENT_EDITED = 'nowo_wiki.comment.edited';

    /** 1.16: a comment (or its whole thread) was deleted. {@see WikiCommentEvent} */
    public const COMMENT_DELETED = 'nowo_wiki.comment.deleted';

    /** 1.16: a thread was resolved. {@see WikiCommentEvent} */
    public const COMMENT_RESOLVED = 'nowo_wiki.comment.resolved';

    /** 1.16: a resolved thread was reopened. {@see WikiCommentEvent} */
    public const COMMENT_REOPENED = 'nowo_wiki.comment.reopened';

    /** 1.16.1: a moderator deleted a whole thread. {@see WikiCommentEvent} (comment null) */
    public const COMMENT_THREAD_DELETED = 'nowo_wiki.comment.thread_deleted';

    /** 1.16.1: a user's comments were erased or unlinked (privacy). {@see WikiCommentAuthorErasedEvent} */
    public const COMMENT_AUTHOR_ERASED = 'nowo_wiki.comment.author_erased';

    /** 1.17: the mentions of an erased person were rewritten in other people's comments. {@see WikiCommentMentionsErasedEvent} */
    public const COMMENT_MENTIONS_ERASED = 'nowo_wiki.comment.mentions_erased';

    /** 1.24 (spec 218): a write through the REST API ({@see WikiApiWriteEvent}), after commit, for the host's audit. */
    public const API_WRITE = 'nowo_wiki.api.write';

    /**
     * 1.24 (audit IF-L2): a save was written, dispatched at once inside its transaction, before {@see self::PAGE_SAVED}
     * (which waits for the outermost commit). Internal: the bundle's co-editing bookkeeping listens to it, because it must
     * run under the log's lock. Hosts listen to {@see self::PAGE_SAVED}. Same {@see WikiPageSavedEvent}.
     */
    public const PAGE_WRITTEN = 'nowo_wiki.page.written';

    /**
     * 1.46: {@see WikiSearchSpacesEvent}, before the SQL of the wiki's SearchKit group (search, results page, recents): a
     * listener may leave spaces out (narrowing only; an exclusion wins). Not dispatched by the wiki's own search page.
     */
    public const SEARCH_KIT_SPACES = 'nowo_wiki.search_kit.spaces';

    /**
     * 1.50: {@see WikiSpaceAccessCheckEvent}, before a rename, icon change (1.56), archive, unarchive or purge of a space by a person, once the
     * space checker answered (its decision is the default): a listener may deny it (a deny sticks) or grant it.
     */
    public const SPACE_ACCESS_CHECK = 'nowo_wiki.space.access_check';

    /** 1.50: a space was renamed (name and/or slug), after commit. {@see WikiSpaceLifecycleEvent} */
    public const SPACE_RENAMED = 'nowo_wiki.space.renamed';

    /** 1.56: the icon of a space was set or cleared, after commit. {@see WikiSpaceLifecycleEvent} */
    public const SPACE_ICON_CHANGED = 'nowo_wiki.space.icon_changed';

    /** 1.50: a space was archived, after commit. {@see WikiSpaceLifecycleEvent} */
    public const SPACE_ARCHIVED = 'nowo_wiki.space.archived';

    /** 1.50: an archived space was brought back, after commit. {@see WikiSpaceLifecycleEvent} */
    public const SPACE_UNARCHIVED = 'nowo_wiki.space.unarchived';

    /** 1.50: a space and everything in it were deleted for good, after the last commit. {@see WikiSpacePurgedEvent} */
    public const SPACE_PURGED = 'nowo_wiki.space.purged';

    /** 2.3: a space was published as a knowledge base ({@see WikiSpaceLifecycleEvent}, action `publish`). */
    public const SPACE_PUBLISHED = 'nowo_wiki.space.published';

    /** 2.3: a space's publication was taken back ({@see WikiSpaceLifecycleEvent}, action `unpublish`). */
    public const SPACE_UNPUBLISHED = 'nowo_wiki.space.unpublished';

    /** 2.3: a page was marked published ({@see WikiPagePublicationEvent}). */
    public const PAGE_PUBLISHED = 'nowo_wiki.page.published';

    /** 2.3: a page's published mark was taken back ({@see WikiPagePublicationEvent}). */
    public const PAGE_UNPUBLISHED = 'nowo_wiki.page.unpublished';

    /**
     * 2.7 (WK-CREATOR-ONLY): a change that affects who may reach a space, on any space (the bundle does not know which
     * spaces the host restricts: filter on your own flag) — grants (reported by the host through
     * `WikiSpaceAccessEventsInterface`), the creator-only mode, the operator's owner recovery, rename, archive,
     * unarchive, trash, restore, delete, publish, unpublish, import and export — with the actor, the space id and the
     * values before and after. After commit. {@see WikiSpaceAccessChangedEvent}.
     */
    public const SPACE_ACCESS_CHANGED = 'nowo_wiki.space.access_changed';

    /**
     * 2.10.0 (client API v1): a client API request refused from authentication on — unknown token, inactive account,
     * lost wiki module, scope, context, budget, or an object out of reach — with the reason, the token id and the person's
     * id when known and the client's network (`/24` or `/64`). Ids and codes only. {@see WikiClientApiDeniedEvent}.
     */
    public const CLIENT_API_DENIED = 'nowo_wiki.client_api.denied';

    /**
     * 2.10.0 (client API v1, spec 281 FR-014): a client signed out with `POST logout` (token id, person id, whether a
     * revoker revoked the token, network). {@see WikiClientLoggedOutEvent}.
     */
    public const CLIENT_API_LOGGED_OUT = 'nowo_wiki.client_api.logged_out';

    /**
     * 2.12.0 (`tree.multi_select`): one page of a bulk action of the page tree (move, archive, delete to the trash,
     * export), one event per page, dispatched after the whole action committed (an export: once the archive was built),
     * for the host's audit. Ids, the title and the action only, never the body. {@see WikiTreeBulkActionEvent}.
     */
    public const PAGE_BULK_ACTION = 'nowo_wiki.page.bulk_action';

    /**
     * 2.15 (`import_api`, Beacon spec 325): an import session's finish() ran (after its commit), once per call: the
     * session key, space, source, actor id and the report's counts. The pages of an import dispatch no
     * {@see self::PAGE_SAVED} or {@see self::PAGE_CREATED}: a host that announces imports listens here, once.
     * {@see WikiImportFinishedEvent}.
     */
    public const IMPORT_FINISHED = 'nowo_wiki.import.finished';

    /**
     * 2.19 (`templates.enabled`): a space template was created (also by "Save as template"), after its write.
     * {@see WikiTemplateEvent}: the space id, the template id and the actor; ids only, never the body.
     */
    public const TEMPLATE_CREATED = 'nowo_wiki.template.created';

    /** 2.19: a space template was changed, after its write. {@see WikiTemplateEvent}. */
    public const TEMPLATE_UPDATED = 'nowo_wiki.template.updated';

    /** 2.19: a space template was deleted, after its write (at most once per template). {@see WikiTemplateEvent}. */
    public const TEMPLATE_DELETED = 'nowo_wiki.template.deleted';

    /**
     * 2.19: a page was created from a template, dispatched after {@see self::PAGE_CREATED} of that page.
     * {@see WikiPageCreatedFromTemplateEvent}: the page id, the space id, the template key and the actor.
     */
    public const PAGE_CREATED_FROM_TEMPLATE = 'nowo_wiki.page.created_from_template';
}
