<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Embed;

use League\CommonMark\Event\DocumentParsedEvent;
use Nowo\MilkdownEditorBundle\Embed\EmbedProvider;
use Nowo\MilkdownEditorBundle\Embed\EmbedProviders;
use Nowo\MilkdownEditorBundle\Embed\ResolvedEmbed;
use Nowo\MilkdownEditorBundle\Markdown\Node\LeafDirective;
use Nowo\MilkdownEditorBundle\ProfileRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

use function array_values;
use function is_array;

/**
 * 2.13.0: checks every `::embed` of a parsed document against the host's providers, once per document.
 *
 * The providers are the registry's entries ({@see WikiEmbedProviderRegistryInterface}) through Milkdown's lenient
 * validator, without those whose template is on one of the host's own origins: Milkdown's `embeds.own_origins` of the
 * default profile and the origin of the current main request (a same-origin frame with `allow-scripts
 * allow-same-origin` can remove its own sandbox). A registry that fails gives no provider (logged without content).
 *
 * Each `::embed` leaf directive gets its verdict in its node data under {@see self::DATA}: the {@see ResolvedEmbed}
 * (frame URL rebuilt from the provider's template) when Milkdown's `EmbedProviders::resolveDirective()` accepts it —
 * no label, exactly `provider` and `id`, a known provider and an id its pattern accepts — else `false`. The renderer
 * ({@see WikiEmbedRenderer}) never reads a URL from the Markdown. Node data is set by code only; no Markdown can write it.
 *
 * Stateless (worker mode): the providers are read for each document, nothing is kept between documents or requests.
 */
final readonly class WikiEmbedResolver
{
    /** Node data key of the verdict (a ResolvedEmbed or false). */
    public const DATA = 'nowo_wiki_embed';

    /**
     * @param WikiEmbedProviderRegistryInterface $registry the host's providers
     * @param ProfileRegistry|null $profiles Milkdown's profiles (`embeds.own_origins` of the default profile)
     * @param RequestStack|null $requestStack the origin of the main request is an own origin too
     * @param LoggerInterface|null $logger logs a failing registry (its class only)
     */
    public function __construct(
        private WikiEmbedProviderRegistryInterface $registry,
        private ?ProfileRegistry $profiles = null,
        private ?RequestStack $requestStack = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The providers allowed to frame in this request.
     */
    public function providers(): EmbedProviders
    {
        $own     = $this->ownOrigins();
        $request = $this->requestStack?->getMainRequest();
        if ($request instanceof Request) {
            $own[] = EmbedProvider::origin($request->getSchemeAndHttpHost());
        }
        try {
            $entries = $this->registry->embedProviders();
        } catch (Throwable $e) {
            $this->logger?->warning('nowo_wiki: the embed provider registry failed ({class}); embeds read as text.', ['class' => $e::class]);

            return EmbedProviders::none();
        }

        return EmbedProviders::fromUntrusted($entries, $own)->withoutOrigins($own);
    }

    /**
     * Sets the verdict of every `::embed` of the document (the providers are read only when there is one).
     */
    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $providers = null;
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof LeafDirective && $node->name === EmbedProvider::DIRECTIVE) {
                $providers ??= $this->providers();
                $node->data->set(self::DATA, $providers->resolveDirective($node->label, $node->attributes) ?? false);
            }
        }
    }

    /**
     * Milkdown's `embeds.own_origins` of the default profile (validated by Milkdown's configuration).
     *
     * @return list<mixed>
     */
    private function ownOrigins(): array
    {
        if (!$this->profiles instanceof ProfileRegistry) {
            return [];
        }
        /** @var array<string, mixed> $settings */
        $settings = $this->profiles->get();
        $embeds   = $settings['embeds'] ?? null;
        $origins  = is_array($embeds) ? ($embeds['own_origins'] ?? null) : null;

        return is_array($origins) ? array_values($origins) : [];
    }
}
