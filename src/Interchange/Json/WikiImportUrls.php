<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

use Nowo\WikiBundle\Entity\WikiSpace;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * 2.11.0: the wiki URLs a JSON outline import writes into the pages — a page's `page_view` URL and an attachment's
 * `attachment_download` URL, path only (tenant paths through the router's decorator, as every other wiki link). The
 * same URLs the editor writes, so an imported page reads like one written in the wiki. Stateless.
 */
final readonly class WikiImportUrls
{
    /**
     * @param UrlGeneratorInterface|null $urlGenerator the router (null: no link can be written)
     * @param array<string, array{path: string, name: string}> $routes `nowo_wiki.routes`
     */
    public function __construct(
        private ?UrlGeneratorInterface $urlGenerator = null,
        private array $routes = [],
    ) {
    }

    /**
     * The URL of a page of the space, or null when it cannot be generated.
     */
    public function pageUrl(WikiSpace $space, string $pageSlug): ?string
    {
        return $this->generate('page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $pageSlug]);
    }

    /**
     * The URL of an attachment of the space, or null when it cannot be generated.
     */
    public function attachmentUrl(WikiSpace $space, string $attachmentId): ?string
    {
        return $this->generate('attachment_download', ['spaceSlug' => $space->getSlug(), 'attachmentId' => $attachmentId]);
    }

    /**
     * Whether attachment URLs can be generated at all (a router and the `attachment_download` route).
     */
    public function canLinkAttachments(): bool
    {
        return $this->urlGenerator instanceof UrlGeneratorInterface && isset($this->routes['attachment_download']);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function generate(string $key, array $parameters): ?string
    {
        $route = $this->routes[$key]['name'] ?? null;
        if ($route === null || !$this->urlGenerator instanceof UrlGeneratorInterface) {
            return null;
        }

        try {
            return $this->urlGenerator->generate($route, $parameters);
        } catch (RoutingException) {
            return null;
        }
    }
}
