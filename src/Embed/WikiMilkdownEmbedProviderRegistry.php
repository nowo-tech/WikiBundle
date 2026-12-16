<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Embed;

use Nowo\MilkdownEditorBundle\Embed\EmbedProviderSourceInterface;
use Nowo\MilkdownEditorBundle\ProfileRegistry;

use function is_array;

/**
 * 2.13.0: the default {@see WikiEmbedProviderRegistryInterface} — the providers the Milkdown editor of the page form
 * offers: the host's Milkdown `EmbedProviderSourceInterface` when it answers for the profile, else the profile's
 * `embeds.providers` (`nowo_milkdown_editor.profiles.<profile>.embeds`). The profile is Milkdown's default profile,
 * the one the wiki's page field uses unless a host sets another through the `nowo_wiki.editor.options` event; such a host aliases
 * the port instead.
 *
 * Stateless: the source is asked on every call, so a provider changed at runtime applies on the next render, also in a
 * kept-alive worker.
 *
 * @internal
 */
final readonly class WikiMilkdownEmbedProviderRegistry implements WikiEmbedProviderRegistryInterface
{
    /**
     * @param ProfileRegistry $profiles Milkdown's editor profiles
     * @param EmbedProviderSourceInterface|null $source the host's runtime providers (Milkdown's port; null: the profile's)
     */
    public function __construct(
        private ProfileRegistry $profiles,
        private ?EmbedProviderSourceInterface $source = null,
    ) {
    }

    public function embedProviders(): array
    {
        $profile = $this->profiles->defaultName();
        $runtime = $this->source?->embedProviders($profile);
        if (is_array($runtime)) {
            return $runtime;
        }
        /** @var array<string, mixed> $settings */
        $settings = $this->profiles->get($profile);
        $embeds   = $settings['embeds'] ?? null;

        return is_array($embeds) && is_array($embeds['providers'] ?? null) ? $embeds['providers'] : [];
    }
}
