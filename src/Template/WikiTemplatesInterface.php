<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\ValueObject\WikiPageSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.19 (WK-TEMPLATES, `templates.enabled`; public service `nowo_wiki.templates`): the page templates of a space (its
 * own, stored in `<prefix>_page_templates`, and the host's from {@see WikiTemplateProviderInterface}) and the pages
 * created from them. Templates are never pages: no reader surface (tree, search, link picker, export, API…) lists them.
 *
 * Rights (owner decision D-20270101-47), through the space checker and the role gates:
 * - use ({@see self::templates()}, {@see self::findByPurpose()}, {@see self::createFromTemplate()}): View, Create and
 *   Edit on the space, and the role gates canCreate() and canEdit(). Anyone else gets `[]` / null / the
 *   not-found exception, exactly as for a missing template.
 * - manage ({@see self::template()}, create / update / delete, {@see self::saveAsTemplate()}): the use rights plus
 *   Manage on the space.
 * A space the person may not view answers like a missing space: {@see WikiTemplateNotFoundException}.
 *
 * Keys: a space template is its UUID, a host template `host:<key>` (valid only if a provider returns it for that
 * space). Stateless (FrankenPHP worker mode).
 */
interface WikiTemplatesInterface
{
    /**
     * The templates the person may use in the space (space templates first, by title, then host templates); `[]` for
     * anyone else.
     *
     * @return list<WikiTemplateSummary>
     */
    public function templates(string $spaceId, WikiUserRef $viewer, ?string $locale = null): array;

    /** A template with its raw body, for a manager of the space; null otherwise (and for a missing key). */
    public function template(string $spaceId, string $key, WikiUserRef $viewer, ?string $locale = null): ?WikiTemplateView;

    /**
     * @throws WikiTemplateNotFoundException without the manage rights (or space)
     * @throws WikiTemplateInvalidException when a field is refused (422)
     * @throws WikiTemplateLimitException at `templates.max_per_space` (422 `limit_reached`)
     * @throws WikiTemplatePurposeTakenException when the purpose is taken (409)
     * @throws TransientStorageFailure after the lost races of a full space (rule 6 `CONFLICT_001`)
     */
    public function createTemplate(string $spaceId, WikiTemplateInput $in, WikiUserRef $actor): WikiTemplateSummary;

    /**
     * @throws WikiTemplateNotFoundException without the manage rights, or for a missing template
     * @throws WikiTemplateInvalidException when a field is refused (422)
     * @throws WikiTemplateVersionConflictException when the template changed since `$expectedVersion` (409)
     * @throws WikiTemplatePurposeTakenException when the new purpose is taken (409)
     */
    public function updateTemplate(string $spaceId, string $templateId, WikiTemplateInput $in, int $expectedVersion, WikiUserRef $actor): WikiTemplateSummary;

    /**
     * @throws WikiTemplateNotFoundException without the manage rights
     *
     * @return bool false when the template was already gone (answered as done)
     */
    public function deleteTemplate(string $spaceId, string $templateId, WikiUserRef $actor): bool;

    /**
     * A new space template from the current revision of a page (an HTML revision is converted to Markdown). The body is
     * copied as is: links to the page's files stay and render under that page's rights (Q-T7); files are not copied.
     *
     * @throws WikiPageNotFoundException when the page is missing, archived, or not readable with every ancestor
     * @throws WikiTemplateNotFoundException without the manage rights in the page's space
     * @throws WikiTemplateInvalidException|WikiTemplateLimitException|WikiTemplatePurposeTakenException as createTemplate()
     */
    public function saveAsTemplate(string $pageId, WikiUserRef $actor, ?string $title = null, ?string $purpose = null): WikiTemplateSummary;

    /**
     * Creates a page from a template: placeholders filled once (built-ins, then `$variables`, then the host resolver),
     * the host's quota asked (`PAGE_CREATE`), the slug suffixed when taken (`slug-2`, `slug-3`…), then the page-create
     * unit. Events: `PAGE_CREATED`, then `PAGE_CREATED_FROM_TEMPLATE`.
     *
     * @param array<string, string> $variables values of the caller's own placeholders (`issue.title`…)
     * @param string|null $parentPageId the parent: an active page of the same space the author may read with every
     *                                  ancestor (else `parent_missing`)
     * @param string|null $title the page title (null: the template's title, rendered)
     *
     * @throws WikiTemplateNotFoundException without the use rights, or for a missing template / key
     * @throws WikiPageNotFoundException `parent_missing`: the parent is missing, of another space, archived, trashed or
     *                                   not readable (one answer for every case)
     * @throws WikiTemplateQuotaException when the host's quota refuses the page (nothing is written)
     */
    public function createFromTemplate(string $spaceId, string $key, WikiUserRef $author, array $variables = [], ?string $parentPageId = null, ?string $title = null, ?string $locale = null): WikiPageSnapshot;

    /** The template with that purpose the person may use: the space's first, then a host one; null otherwise. */
    public function findByPurpose(string $spaceId, string $purpose, WikiUserRef $viewer, ?string $locale = null): ?WikiTemplateSummary;
}
