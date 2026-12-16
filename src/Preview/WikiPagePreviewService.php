<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\LinkPicker\WikiLinkTenantResolverInterface;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Markdown\WikiViewerMarkdownRendererInterface;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Search\WikiPlainText;
use Nowo\WikiBundle\Security\WikiHtmlSanitizerInterface;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Symfony\Component\Security\Core\User\UserInterface;

use function in_array;
use function max;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function rtrim;

/**
 * 2.12.0: the data of a page's hover preview ({@see WikiPagePreview}) for one reader, or null.
 *
 * Null — which the endpoint answers exactly like a missing page — for an id that is not a page id (any byte that
 * differs from the stored id), a missing, archived or trashed page, a page of an archived or trashed space, a page the
 * reader may not read with every ancestor ({@see WikiSpaceGuard::isPageReadable()}), and a page of another wiki unless
 * both wikis are of the **same tenant** ({@see WikiLinkTenantResolverInterface}, the same non-null key) and that wiki is
 * one of the reader's wikis they may read ({@see WikiReadableSpaces}: the tenant / team resolver's list and View). The wiki the preview is asked from must be readable too, and the reader must pass the
 * general list gate.
 *
 * The excerpt is the plain text ({@see WikiPlainText::fromHtml()}) of the **reader's own render** of the current
 * revision, sanitized like the page body (page links read with the titles of pages they may read, hidden ones read as
 * nothing), never the stored Markdown or HTML source; control and format characters are removed and it is cut to
 * `preview.excerpt_length` characters. Stateless (FrankenPHP worker mode): every decision is made per call, nothing is
 * kept between calls.
 */
final readonly class WikiPagePreviewService
{
    /** A page id as the bundle writes them (any other value is not a page, answered as missing). */
    public const PAGE_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** Default length of the excerpt, in characters. */
    public const EXCERPT_LENGTH = 200;

    /**
     * @param int $excerptLength `preview.excerpt_length`
     * @param WikiReadableSpaces|null $readableSpaces the reader's spaces (audit ZLF-I-3; null: no preview across wikis)
     */
    public function __construct(
        private WikiPageRepositoryInterface $pages,
        private WikiSpaceGuard $guard,
        private WikiAccessCheckerInterface $accessChecker,
        private WikiMarkdownRendererInterface $renderer,
        private WikiHtmlSanitizerInterface $sanitizer,
        private WikiRenderContext $renderContext,
        private ?WikiLinkTenantResolverInterface $tenants = null,
        private int $excerptLength = self::EXCERPT_LENGTH,
        private ?WikiReadableSpaces $readableSpaces = null,
    ) {
    }

    /**
     * The preview of the page for the reader, asked from a page of `$from` (null: missing or not readable).
     */
    public function preview(UserInterface $user, ?WikiSpace $from, string $pageId): ?WikiPagePreview
    {
        $page = $this->readablePage($user, $from, $pageId);
        if (!$page instanceof WikiPage) {
            return null;
        }

        return new WikiPagePreview(
            $page->getId(),
            self::withoutFormatCharacters($page->getTitle()),
            self::withoutFormatCharacters($page->getSpace()->getName()),
            $this->excerpt($page),
            $page->getUpdatedAt(),
        );
    }

    /**
     * The page, when every rule of the class description lets the reader see its preview.
     */
    private function readablePage(UserInterface $user, ?WikiSpace $from, string $pageId): ?WikiPage
    {
        if (!$from instanceof WikiSpace || preg_match(self::PAGE_ID, $pageId) !== 1 || !$this->accessChecker->canList($user)) {
            return null;
        }
        $page = $this->pages->findById($pageId);
        if (!$page instanceof WikiPage || $page->getId() !== $pageId || $page->isArchived()) {
            return null;
        }
        $space = $page->getSpace();
        if ($space->isArchived() || $space->isTrashed() || !$this->inReach($user, $from, $space)) {
            return null;
        }

        return $this->guard->isPageReadable($user, $space, $page) ? $page : null;
    }

    /**
     * The page's own wiki, or a readable wiki of the same tenant that is one of the reader's wikis
     * ({@see WikiReadableSpaces}; never across tenants: a null key matches nothing).
     */
    private function inReach(UserInterface $user, WikiSpace $from, WikiSpace $space): bool
    {
        if ($space->getId() === $from->getId()) {
            return true;
        }
        $tenant = $this->tenants?->tenantOf(WikiSnapshots::space($from));

        return $tenant !== null
            && $this->tenants?->tenantOf(WikiSnapshots::space($space)) === $tenant
            && $this->guard->isGranted($user, WikiAction::View, $space)
            // Audit ZLF-I-3: and one of the reader's own wikis (the tenant / team resolver's list), as the quick-access lists.
            && $this->readableSpaces instanceof WikiReadableSpaces
            && in_array($space->getId(), $this->readableSpaces->forView($user, $from)->spaceIds(), true);
    }

    private function excerpt(WikiPage $page): string
    {
        $revision = $page->getCurrentRevision();
        if (!$revision instanceof WikiPageRevision) {
            return '';
        }
        $markdown = $revision->getContentMarkdown();
        $renderer = $this->renderer;
        $html     = $markdown !== null && $renderer instanceof WikiViewerMarkdownRendererInterface
            ? $this->sanitizer->sanitize($this->renderContext->within($page->getSpace(), $page, static fn (): string => $renderer->renderForViewer($markdown)))
            // An HTML revision, or a viewer-neutral renderer: the stored HTML, sanitized again as the page view does.
            : $this->sanitizer->sanitize($revision->getContentHtml());

        return self::cut(self::withoutFormatCharacters(WikiPlainText::fromHtml($html)), max(1, $this->excerptLength));
    }

    /**
     * Text without control and format characters (bidi overrides, zero-width: audit RY-I1), on one line.
     */
    public static function withoutFormatCharacters(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', $text));
    }

    /**
     * At most `$length` characters; a cut text ends with an ellipsis (within the length).
     */
    public static function cut(string $text, int $length): string
    {
        if (mb_strlen($text, 'UTF-8') <= $length) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, max(0, $length - 1), 'UTF-8')) . '…';
    }
}
