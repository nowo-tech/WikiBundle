<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function preg_match;

/**
 * 2.3: public URLs of public pages and the public space segments — the `nowo_wiki_published_page` route with the owner's `{scope}` segment. A page
 * whose owner has no segment, or an application that did not load the public routes, gets none. Stateless.
 *
 * @internal
 */
final readonly class WikiPublishedUrls
{
    public function __construct(
        private WikiPublishedScopeResolverInterface $scopes,
        private ?UrlGeneratorInterface $urlGenerator = null,
        private WikiPublishedSpaceSegmentResolverInterface $spaces = new WikiPublishedSlugSpaceSegmentResolver(),
    ) {
    }

    /**
     * The public `{spaceSlug}` segment of a space (the host's mapping, checked against the route requirement), or null
     * when it has none.
     */
    public function spaceSegment(WikiSpace $space): ?string
    {
        $segment = $this->spaces->segment(self::scopeOf($space), $space->getSlug());

        return $segment !== null && preg_match('/\A' . WikiPublishedRoutes::SLUG . '\z/', $segment) === 1 ? $segment : null;
    }

    /**
     * The internal slug of a public space segment of the owner, or null: only when the mapping gives the same segment
     * back (an internal slug the host maps to another segment never resolves publicly).
     */
    public function spaceSlug(WikiPublishedScope $scope, string $segment): ?string
    {
        $slug = $this->spaces->spaceSlug($scope, $segment);

        return $slug !== null && $this->spaces->segment($scope, $slug) === $segment ? $slug : null;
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
        $space   = $this->spaceSegment($page->getSpace());

        return $segment === null || $space === null ? null : ['scope' => $segment, 'spaceSlug' => $space, 'pageSlug' => $page->getSlug()];
    }

    /** The public URL of a space's index (absolute or path), or null. */
    public function spaceUrl(WikiSpace $space, int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): ?string
    {
        $segment = $this->scopes->segment(self::scopeOf($space));
        $public  = $this->spaceSegment($space);

        return $segment === null || $public === null ? null : $this->generate(WikiPublishedRoutes::SPACE, ['scope' => $segment, 'spaceSlug' => $public], $referenceType);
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
