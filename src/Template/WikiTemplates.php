<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\DependencyInjection\Configuration;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiPageCreatedFromTemplateEvent;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Event\WikiTemplateEvent;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Security\WikiPageVisibility;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiInvalidIconException;
use Nowo\WikiBundle\Service\WikiInvalidSlugException;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageMoveException;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiPageServiceInterface;
use Nowo\WikiBundle\Service\WikiQuotaGate;
use Nowo\WikiBundle\Service\WikiSlugTakenException;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\WikiPageSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_values;
use function is_string;
use function method_exists;
use function preg_match;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function usort;

use const PHP_INT_MAX;

/**
 * 2.19 (WK-TEMPLATES): {@see WikiTemplatesInterface} over {@see DoctrineWikiTemplateStore}, the host providers and the
 * page service. See the interface for the rights; the host providers are asked only after the use rights were granted,
 * and again for the space of every createFromTemplate() (a `host:` key of another tenant is not found).
 *
 * Stateless (FrankenPHP worker mode): no memo between calls; the readability decisions are local to one call.
 */
final readonly class WikiTemplates implements WikiTemplatesInterface
{
    /** Default of `templates.max_per_space`. */
    public const DEFAULT_MAX_PER_SPACE = 50;

    /** Default of `templates.max_body_bytes` (256 KiB). */
    public const DEFAULT_MAX_BODY_BYTES = 262144;

    /** A space template key: a lowercase UUID. */
    public const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** Inserts tried by createFromTemplate() without the page tree when the free slug is taken meanwhile. */
    private const SLUG_ATTEMPTS = 3;

    /** Longest base slug: the page column holds 120 characters, minus room for a `-<n>` suffix. */
    private const MAX_SLUG = 112;

    /**
     * @param iterable<WikiTemplateProviderInterface> $providers the host providers (tag `nowo_wiki.template_provider`)
     * @param string $editorType `editor.type`: Markdown pages (markdown, milkdown) or HTML pages (tiptap)
     */
    public function __construct(
        private DoctrineWikiTemplateStore $store,
        private WikiTemplateRenderer $renderer,
        private WikiSpaceRepositoryInterface $spaces,
        private WikiPageRepositoryInterface $pages,
        private WikiSpaceAccessCheckerInterface $checker,
        private WikiAccessCheckerInterface $roles,
        private WikiPageServiceInterface $pageService,
        private WikiSlugger $slugger,
        private string $editorType = Configuration::EDITOR_TIPTAP,
        private iterable $providers = [],
        private ?WikiTemplatePlaceholderResolverInterface $resolver = null,
        private ?WikiQuotaGate $quota = null,
        private ?WikiPageMover $mover = null,
        private ?WikiPageIconService $icons = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?WikiEventDeferral $deferral = null,
        private WikiMarkdownConverter $markdown = new WikiMarkdownConverter(),
        private ClockInterface $clock = new WikiTemplateClock(),
        private int $maxPerSpace = self::DEFAULT_MAX_PER_SPACE,
        private int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        private int $maxPlaceholders = WikiTemplateRenderer::DEFAULT_MAX_PLACEHOLDERS,
        private string $defaultLocale = 'en',
    ) {
    }

    public function templates(string $spaceId, WikiUserRef $viewer, ?string $locale = null): array
    {
        $user  = WikiUserRefs::securityUser($viewer);
        $space = $this->usableSpace($spaceId, $user);
        if (!$space instanceof WikiSpace) {
            return [];
        }
        $list = [];
        foreach ($this->store->all($space->getId()) as $row) {
            $list[] = $row->summary();
        }
        foreach ($this->hostTemplates($space, $viewer, $locale) as $definition) {
            $list[] = self::hostSummary($definition);
        }

        return $list;
    }

    public function template(string $spaceId, string $key, WikiUserRef $viewer, ?string $locale = null): ?WikiTemplateView
    {
        $user  = WikiUserRefs::securityUser($viewer);
        $space = $this->usableSpace($spaceId, $user);
        if (!$space instanceof WikiSpace || !$this->checker->isGranted($user, WikiAction::Manage, $space)) {
            return null;
        }
        [$title, $body, $summary] = $this->resolveKey($space, $key, $viewer, $locale) ?? [null, null, null];

        return $summary instanceof WikiTemplateSummary && is_string($body) && is_string($title) ? new WikiTemplateView($summary, $body) : null;
    }

    public function createTemplate(string $spaceId, WikiTemplateInput $in, WikiUserRef $actor): WikiTemplateSummary
    {
        $space = $this->managedSpace($spaceId, $actor);

        return $this->insert($space, $in, $actor);
    }

    public function updateTemplate(string $spaceId, string $templateId, WikiTemplateInput $in, int $expectedVersion, WikiUserRef $actor): WikiTemplateSummary
    {
        $space = $this->managedSpace($spaceId, $actor);
        if (preg_match(self::UUID, $templateId) !== 1) {
            throw new WikiTemplateNotFoundException();
        }
        $this->validate($in);
        $row = $this->store->update($space->getId(), $templateId, $in, $expectedVersion);
        $this->event(new WikiTemplateEvent($space->getId(), $row->id, $actor), WikiEvents::TEMPLATE_UPDATED);

        return $row->summary();
    }

    public function deleteTemplate(string $spaceId, string $templateId, WikiUserRef $actor): bool
    {
        $space = $this->managedSpace($spaceId, $actor);
        if (preg_match(self::UUID, $templateId) !== 1 || !$this->store->delete($space->getId(), $templateId)) {
            return false;
        }
        $this->event(new WikiTemplateEvent($space->getId(), $templateId, $actor), WikiEvents::TEMPLATE_DELETED);

        return true;
    }

    public function saveAsTemplate(string $pageId, WikiUserRef $actor, ?string $title = null, ?string $purpose = null): WikiTemplateSummary
    {
        $user      = WikiUserRefs::securityUser($actor);
        $page      = $this->pages->findById($pageId);
        $revision  = $page?->getCurrentRevision();
        $decisions = [];
        if (!$page instanceof WikiPage || $page->getId() !== $pageId || $page->isArchived() || !$revision instanceof WikiPageRevision
            || !$this->checker->isGranted($user, WikiAction::View, $page->getSpace())
            || !WikiPageVisibility::isReadable($this->checker, $user, $page->getSpace(), $page, $decisions)) {
            throw new WikiPageNotFoundException('Page not found.');
        }
        $space = $this->managedSpace($page->getSpace()->getId(), $actor);
        // The current revision as read now (a save after this read is not in the template).
        $body = $revision->isMarkdown() ? (string) $revision->getContentMarkdown() : $this->markdown->htmlToMarkdown($revision->getContentHtml());

        // Audit ZWC I-6: an icon the configuration no longer allows is dropped (the template has none), not refused.
        $icon = $page->getIcon();
        if ($icon !== null && (!$this->icons instanceof WikiPageIconService || !$this->icons->isAllowed($icon))) {
            $icon = null;
        }

        return $this->insert($space, new WikiTemplateInput($title ?? $page->getTitle(), $body, $icon, $purpose), $actor, $page->getId(), $revision->getRevisionNumber());
    }

    public function createFromTemplate(string $spaceId, string $key, WikiUserRef $author, array $variables = [], ?string $parentPageId = null, ?string $title = null, ?string $locale = null): WikiPageSnapshot
    {
        $user     = WikiUserRefs::securityUser($author);
        $prepared = $this->prepare($spaceId, $key, $author, $variables, $title, $locale);
        $space    = $prepared->space;

        // ZVX L5: the host's quota, as every page create; nothing is written when it refuses.
        $refusal = $this->quota?->refusal(WikiQuotaCheckEvent::PAGE_CREATE, $user, $space);
        if ($refusal !== null) {
            throw new WikiTemplateQuotaException($refusal);
        }
        $parent = $parentPageId === null ? null : $this->parent($space, $user, $parentPageId);
        $create = fn (): WikiPage => $this->pageService->create($space, $prepared->title, $prepared->content, WikiUserRefs::object($author), $parent, $this->freeSlug($space, $prepared->title), $prepared->format);
        $page   = $this->write($space, $parent, $create);
        $this->created($page, $prepared, $author);

        return WikiSnapshots::page($page);
    }

    /**
     * The page a template gives, rendered now (the copy is taken at this read: a later edit or delete of the template
     * does not change it): its title (the caller's, else the rendered template title), its body in the space's format
     * (Markdown, or HTML through the Markdown conversion) and the template's icon. Nothing is written. Used by the
     * "New page" form with a template, which places the page itself.
     *
     * @param array<string, string> $variables
     *
     * @throws WikiTemplateNotFoundException when the key is not a template the person may use in that space
     *
     * @internal
     */
    public function prepare(string $spaceId, string $key, WikiUserRef $author, array $variables = [], ?string $title = null, ?string $locale = null): WikiPreparedPage
    {
        $user  = WikiUserRefs::securityUser($author);
        $space = $this->usableSpace($spaceId, $user);
        $found = $space instanceof WikiSpace ? $this->resolveKey($space, $key, $author, $locale) : null;
        if (!$space instanceof WikiSpace || $found === null) {
            throw new WikiTemplateNotFoundException();
        }
        [$templateTitle, $templateBody, $summary] = $found;
        $context                                  = new WikiTemplateContext($space->getId(), $space->getName(), $author, self::label(WikiUserRefs::object($author)), $this->locale($locale), $this->clock->now(), self::variables($variables), $summary->key);
        $rendered                                 = $this->renderer->render($templateTitle, $templateBody, $title !== null && trim($title) !== '' ? $title : null, $context, $this->resolver);
        $pageTitle                                = $rendered['title'] !== '' ? $rendered['title'] : $summary->title;
        $markdown                                 = Configuration::storesMarkdown($this->editorType);

        return new WikiPreparedPage(
            $space,
            $summary->key,
            $pageTitle,
            $markdown ? $rendered['body'] : $this->markdown->markdownToHtml($rendered['body']),
            $markdown ? WikiPageRevision::FORMAT_MARKDOWN : WikiPageRevision::FORMAT_HTML,
            $summary->icon,
        );
    }

    /**
     * After the page of a template was created: the template's icon (best effort: the page is committed) and
     * {@see WikiEvents::PAGE_CREATED_FROM_TEMPLATE}.
     *
     * @internal
     */
    public function created(WikiPage $page, WikiPreparedPage $prepared, WikiUserRef $author): void
    {
        if ($prepared->icon !== null && $this->icons instanceof WikiPageIconService) {
            try {
                // @igor-ignore - WikiPageIconService is stateless: setIcon() writes the page row, the service keeps nothing.
                $this->icons->setIcon($page, $prepared->icon);
            } catch (WikiInvalidIconException|WikiPageArchivedException|WikiPageNotFoundException|TransientStorageFailure) {
                // The page is committed: an icon that is no longer allowed, or the page archived meanwhile, leaves it without one.
            }
        }
        $this->event(new WikiPageCreatedFromTemplateEvent($page->getId(), $prepared->space->getId(), $prepared->key, $author), WikiEvents::PAGE_CREATED_FROM_TEMPLATE);
    }

    /**
     * The first slug of the title not taken in the space: `<slug>`, `<slug>-2`, `<slug>-3`, … (as the duplicator). Call
     * it inside the page-create unit (under the space lock with the page tree).
     *
     * @internal
     */
    public function freeSlug(WikiSpace $space, string $title): string
    {
        $base = $this->baseSlug($title);
        // Audit ZWC-7: one read of the taken slugs (`<slug>` or `<slug>-…`), then the suffix in PHP.
        $taken = $this->store->takenSlugs($space->getId(), $base);
        $slug  = $base;
        for ($n = 2; isset($taken[$slug]); ++$n) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    public function findByPurpose(string $spaceId, string $purpose, WikiUserRef $viewer, ?string $locale = null): ?WikiTemplateSummary
    {
        $user  = WikiUserRefs::securityUser($viewer);
        $space = $this->usableSpace($spaceId, $user);
        if (!$space instanceof WikiSpace || preg_match(WikiTemplateInput::PURPOSE_PATTERN, $purpose) !== 1) {
            return null;
        }
        $row = $this->store->findByPurpose($space->getId(), $purpose);
        if ($row instanceof WikiTemplateRow) {
            return $row->summary();
        }
        foreach ($this->hostTemplates($space, $viewer, $locale) as $definition) {
            if ($definition->purpose === $purpose) {
                return self::hostSummary($definition);
            }
        }

        return null;
    }

    /**
     * Whether the person may use templates in the space: View, Create and Edit on it, and the role gates.
     */
    public function canUse(UserInterface $user, WikiSpace $space): bool
    {
        return $this->roles->canCreate($user) && $this->roles->canEdit($user)
            && $this->checker->isGranted($user, WikiAction::View, $space)
            && $this->checker->isGranted($user, WikiAction::Create, $space)
            && $this->checker->isGranted($user, WikiAction::Edit, $space);
    }

    /** Whether the person may manage the space's templates: the use rights plus Manage. */
    public function canManage(UserInterface $user, WikiSpace $space): bool
    {
        return $this->canUse($user, $space) && $this->checker->isGranted($user, WikiAction::Manage, $space);
    }

    /**
     * @throws WikiTemplateNotFoundException without the manage rights
     */
    private function managedSpace(string $spaceId, WikiUserRef $actor): WikiSpace
    {
        $user  = WikiUserRefs::securityUser($actor);
        $space = $this->usableSpace($spaceId, $user);
        if (!$space instanceof WikiSpace || !$this->checker->isGranted($user, WikiAction::Manage, $space)) {
            throw new WikiTemplateNotFoundException();
        }

        return $space;
    }

    /** The space with exactly that id when the person may use templates in it, else null. */
    private function usableSpace(string $spaceId, UserInterface $user): ?WikiSpace
    {
        $space = $this->spaces->findById($spaceId);

        return $space instanceof WikiSpace && $space->getId() === $spaceId && $this->canUse($user, $space) ? $space : null;
    }

    /**
     * @throws TransientStorageFailure|WikiTemplateInvalidException|WikiTemplateLimitException|WikiTemplatePurposeTakenException
     */
    private function insert(WikiSpace $space, WikiTemplateInput $in, WikiUserRef $actor, ?string $sourcePageId = null, ?int $sourceRevision = null): WikiTemplateSummary
    {
        $this->validate($in);
        $row = $this->store->insert($space->getId(), $in, $actor->id, $this->maxPerSpace);
        $this->event(new WikiTemplateEvent($space->getId(), $row->id, $actor, $sourcePageId, $sourceRevision), WikiEvents::TEMPLATE_CREATED);

        return $row->summary();
    }

    /**
     * The checks that depend on the configuration: the icon's format, the body size and the placeholder count.
     *
     * @throws WikiTemplateInvalidException
     */
    private function validate(WikiTemplateInput $in): void
    {
        if ($in->icon !== null && (!$this->icons instanceof WikiPageIconService || !$this->icons->isAllowed($in->icon))) {
            throw new WikiTemplateInvalidException('icon');
        }
        if (strlen($in->bodyMarkdown) > $this->maxBodyBytes) {
            throw new WikiTemplateInvalidException('body');
        }
        if ($this->renderer->count($in->title, $in->bodyMarkdown) > $this->maxPlaceholders) {
            throw new WikiTemplateInvalidException(WikiTemplateInvalidException::TOO_MANY_PLACEHOLDERS);
        }
    }

    /**
     * The title, body and summary of a key for that space (a host key only if a provider returns it for this scope).
     *
     * @return array{0: string, 1: string, 2: WikiTemplateSummary}|null
     */
    private function resolveKey(WikiSpace $space, string $key, WikiUserRef $viewer, ?string $locale): ?array
    {
        if (str_starts_with($key, WikiTemplateSummary::HOST_PREFIX)) {
            $hostKey = substr($key, strlen(WikiTemplateSummary::HOST_PREFIX));
            foreach ($this->hostTemplates($space, $viewer, $locale) as $definition) {
                if ($definition->key === $hostKey) {
                    return [$definition->title, $definition->bodyMarkdown, self::hostSummary($definition)];
                }
            }

            return null;
        }
        if (preg_match(self::UUID, $key) !== 1) {
            return null;
        }
        $row = $this->store->find($space->getId(), $key);

        return $row instanceof WikiTemplateRow ? [$row->title, $row->bodyMarkdown, $row->summary()] : null;
    }

    /**
     * The host templates of the space for the person (asked only after the use rights were granted), by key, the first
     * provider's wins; by title.
     *
     * @return list<WikiTemplateDefinition>
     */
    private function hostTemplates(WikiSpace $space, WikiUserRef $viewer, ?string $locale): array
    {
        $scope = new WikiTemplateScope(WikiSnapshots::space($space), $viewer, $this->locale($locale));
        $found = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->templates($scope) as $definition) {
                if ($definition instanceof WikiTemplateDefinition && !isset($found[$definition->key])) {
                    $found[$definition->key] = $definition;
                }
            }
        }
        $list = array_values($found);
        usort($list, static fn (WikiTemplateDefinition $a, WikiTemplateDefinition $b): int => [$a->title, $a->key] <=> [$b->title, $b->key]);

        return $list;
    }

    private static function hostSummary(WikiTemplateDefinition $definition): WikiTemplateSummary
    {
        return new WikiTemplateSummary(WikiTemplateSummary::HOST_PREFIX . $definition->key, WikiTemplateSummary::SOURCE_HOST, $definition->title, $definition->icon, $definition->purpose, $definition->description);
    }

    /**
     * The parent of the new page: an active page of the space the author may read with every ancestor and create
     * under; one answer (`parent_missing`) for every other case.
     *
     * @throws WikiPageNotFoundException
     */
    private function parent(WikiSpace $space, UserInterface $user, string $parentPageId): WikiPage
    {
        $parent    = $this->pages->findById($parentPageId);
        $decisions = [];
        if (!$parent instanceof WikiPage || $parent->getId() !== $parentPageId || $parent->getSpace()->getId() !== $space->getId()
            || $parent->isArchived() || $this->isDraft($parent)
            || !WikiPageVisibility::isReadable($this->checker, $user, $space, $parent, $decisions)
            || !$this->checker->isGranted($user, WikiAction::Create, $space, $parent)) {
            throw new WikiPageNotFoundException('parent_missing');
        }

        return $parent;
    }

    /**
     * The hook of 2.20 (drafts): a draft parent is refused like a missing one. No page is a draft in 2.19.
     */
    private function isDraft(WikiPage $page): bool
    {
        unset($page);

        return false;
    }

    /**
     * The page-create unit: with the page tree, the mover's (the space lock, the parent judged again on the locked rows,
     * last among its siblings); without it, the page service's, the free slug chosen again when a create took it
     * meanwhile (no locking read before the insert).
     *
     * @param callable(): WikiPage $create
     *
     * @throws WikiPageNotFoundException `parent_missing` when the parent went away meanwhile
     */
    private function write(WikiSpace $space, ?WikiPage $parent, callable $create): WikiPage
    {
        if ($this->mover instanceof WikiPageMover) {
            try {
                return $this->mover->createAt($space, $parent, PHP_INT_MAX, $create)->page;
            } catch (WikiPageMoveException $exception) {
                if ($exception->reason === 'parent_missing') {
                    throw new WikiPageNotFoundException('parent_missing', $exception->getCode(), $exception);
                }

                throw $exception;
            }
        }
        for ($attempt = 1;; ++$attempt) {
            try {
                return $create();
            } catch (WikiSlugTakenException|UniqueConstraintViolationException $exception) {
                if ($attempt >= self::SLUG_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /** The slug the title gives (`page` when it gives none). */
    private function baseSlug(string $title): string
    {
        try {
            $base = rtrim(substr($this->slugger->slugify($title), 0, self::MAX_SLUG), '-');
        } catch (WikiInvalidSlugException) {
            return 'page';
        }

        return $this->slugger->isValid($base) ? $base : 'page';
    }

    private function event(object $event, string $name): void
    {
        if (!$this->dispatcher instanceof EventDispatcherInterface) {
            return;
        }
        if ($this->deferral instanceof WikiEventDeferral) {
            $this->deferral->dispatch($this->dispatcher, $event, $name);

            return;
        }
        $this->dispatcher->dispatch($event, $name);
    }

    private function locale(?string $locale): string
    {
        return $locale !== null && $locale !== '' ? $locale : $this->defaultLocale;
    }

    /** The `author` built-in: the person's display name (`getDisplayName()`, `getName()`), else nothing. */
    private static function label(object $user): string
    {
        foreach (['getDisplayName', 'getName'] as $method) {
            $name = method_exists($user, $method) ? $user->{$method}() : null;
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        return '';
    }

    /**
     * The caller's variables with a placeholder name and a string value.
     *
     * @param array<mixed> $variables
     *
     * @return array<string, string>
     */
    private static function variables(array $variables): array
    {
        $out = [];
        foreach ($variables as $name => $value) {
            if (is_string($name) && is_string($value) && preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*$/', $name) === 1 && strlen($name) <= WikiTemplateRenderer::MAX_NAME) {
                $out[$name] = $value;
            }
        }

        return $out;
    }
}
