<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Embed;

/**
 * 2.13.0: the host's allowlist of embed providers for the server render of `::embed{provider=<name> id=<id>}` (public
 * port, SemVer; REQ-ARCH-001 rule 3: no framework type in the signature).
 *
 * Each entry is a map with the keys of nowo-tech/milkdown-editor-bundle's `embeds.providers` (`name`, `match`, `id`,
 * `template`, `aspect`, `title`). The bundle checks every entry it receives with Milkdown's lenient validator
 * (`EmbedProviders::fromUntrusted()`): an invalid entry, a repeated name, an entry past the 20th or a template on one of
 * the host's own origins is dropped, never framed. The page then reads the directive as plain text.
 *
 * The default, {@see WikiMilkdownEmbedProviderRegistry}, reads what the editor reads: Milkdown's
 * `EmbedProviderSourceInterface` when the host aliased it, else the `embeds.providers` of Milkdown's default profile, so
 * a host configures its providers once. A host whose providers live elsewhere aliases this interface:
 *
 *     services:
 *         Nowo\WikiBundle\Embed\WikiEmbedProviderRegistryInterface: '@App\Wiki\EmbedProviderRegistry'
 *
 * The registry is asked once per rendered document that holds an `::embed`. Keep no state between calls and cache
 * nothing across requests (FrankenPHP worker mode without kernel reset: the same instance answers every request).
 */
interface WikiEmbedProviderRegistryInterface
{
    /**
     * The raw provider entries (none: embeds read as text).
     *
     * @return array<mixed> entries with name, match, id, template, aspect and title (checked by the bundle)
     */
    public function embedProviders(): array;
}
