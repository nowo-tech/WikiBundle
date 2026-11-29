<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * 2.3: public URLs of public pages — the `nowo_wiki_published_page` route with the owner's `{scope}` segment. A page
 * whose owner has no segment, or an application that did not load the public routes, gets none. Stateless.
 *
 * @internal
 */
final readonly class WikiPublishedUrls
{
    public function __construct(
        private WikiPublishedScopeResolverInterface $scopes,
        private ?UrlGeneratorInterface $urlGenerator = null,
    ) {
    }

    /** The scope of a space's owner. */
    public static function scopeOf(WikiSpace $space): WikiPublishedScope
    {
        return new WikiPublishedScope($space->getOwnerScopeType(), $space->getOwnerScopeId());
    }

    /**
     * The public route parameters of a page, or null when its owner has no public URL segment.
     *
     * @return array{scope: string, spaceSlug: string, pageSlug: string}|null
     */
    public function pageParameters(WikiPage $page): ?array
    {
        $segment = $this->scopes->segment(self::scopeOf($page->getSpace()));

        return $segment === null ? null : ['scope' => $segment, 'spaceSlug' => $page->getSpace()->getSlug(), 'pageSlug' => $page->getSlug()];
    }

    /** The public URL of a space's index (absolute or path), or null. */
    public function spaceUrl(WikiSpace $space, int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): ?string
    {
        $segment = $this->scopes->segment(self::scopeOf($space));

        return $segment === null ? null : $this->generate(WikiPublishedRoutes::SPACE, ['scope' => $segment, 'spaceSlug' => $space->getSlug()], $referenceType);
    }

    /** The public URL of a page (absolute or path), or null. */
    public function pageUrl(WikiPage $page, int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): ?string
    {
        $parameters = $this->pageParameters($page);

        return $parameters === null ? null : $this->generate(WikiPublishedRoutes::PAGE, $parameters, $referenceType);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function generate(string $route, array $parameters, int $referenceType): ?string
    {
        if (!$this->urlGenerator instanceof UrlGeneratorInterface) {
            return null;
        }
        try {
            return $this->urlGenerator->generate($route, $parameters, $referenceType);
        } catch (RoutingException) {
            return null;
        }
    }
}
