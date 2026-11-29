<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use RuntimeException;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * 2.3: route loader of the `nowo_wiki_published` resource type — the anonymous routes of {@see WikiPublishedController}
 * ({@see WikiPublishedRoutes}). The host imports it with its own prefix (and host, if any), outside every firewall that
 * requires a login. With `published_spaces.enabled: false` the loader is not registered at all.
 */
final class WikiPublishedRouteLoader extends Loader
{
    private bool $loaded = false;

    /**
     * @param string $scopeRequirement requirement of the `{scope}` segment
     */
    public function __construct(private readonly string $scopeRequirement = WikiPublishedOwnerIdScopeResolver::SEGMENT)
    {
        parent::__construct();
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if ($this->loaded) {
            throw new RuntimeException('Published wiki routes already loaded.');
        }
        // @igor-ignore - Route loader builds routes at compile/cache warm; not per-request mutation.
        $this->loaded = true;
        $collection   = new RouteCollection();
        foreach (WikiPublishedRoutes::ROUTES as $name => [$path, $method]) {
            $collection->add($name, new Route(
                $path,
                ['_controller' => WikiPublishedController::class . '::' . $method, '_stateless' => true],
                ['scope' => $this->scopeRequirement, 'spaceSlug' => WikiPublishedRoutes::SLUG, 'pageSlug' => WikiPublishedRoutes::SLUG],
                [],
                '',
                [],
                ['GET', 'HEAD'],
            ));
        }

        return $collection;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === 'nowo_wiki_published';
    }
}
