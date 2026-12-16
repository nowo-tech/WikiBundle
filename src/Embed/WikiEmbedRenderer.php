<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Embed;

use Nowo\MilkdownEditorBundle\Embed\EmbedProvider;
use Nowo\MilkdownEditorBundle\Embed\ResolvedEmbed;
use Nowo\MilkdownEditorBundle\Markdown\DialectRenderer;
use Nowo\MilkdownEditorBundle\Markdown\Node\LeafDirective;
use Nowo\WikiBundle\Markdown\Milkdown\WikiFilePreviewFrames;
use Nowo\WikiBundle\Markdown\Milkdown\WikiLeafDirectiveRenderer;

use function in_array;
use function trim;

/**
 * 2.13.0: the HTML of an `::embed` leaf directive, from the verdict {@see WikiEmbedResolver} left in its node data. One
 * instance per Markdown environment of the wiki renderer:
 *
 * - {@see self::MODE_FRAME} (the per-viewer render): an accepted embed is an `<iframe>` whose `src` is the URL rebuilt
 *   from the provider's template, with {@see self::SANDBOX}, `allow="fullscreen"`, `referrerpolicy="no-referrer"`,
 *   `loading="lazy"` and the provider's title, in an aspect-ratio box (a class per ratio, no inline style). The frame
 *   leaves the render as a {@see WikiFilePreviewFrames} placeholder and is put back after the wiki sanitizer, only in a
 *   render that asked for frames (the page view); anywhere else it reads as the link card.
 * - {@see self::MODE_LINK} (the public render of published pages): an accepted embed is a link card to the same https
 *   URL, named by the provider's title.
 * - {@see self::MODE_TEXT} (the neutral render cache: search, excerpts, AI context): an accepted embed is its provider's
 *   title as text — no URL.
 *
 * An accepted embed past {@see WikiEmbedResolver::MAX_FRAMES_PER_DOCUMENT} of its document is a link card in frame mode.
 *
 * A refused directive (label, extra attribute, unknown provider, refused id, a template on an own origin) is plain
 * escaped text in every mode: the label, else `embed · provider: <name>`; never a frame and never a link.
 *
 * Stateless.
 */
final readonly class WikiEmbedRenderer
{
    public const MODE_FRAME = 'frame';
    public const MODE_LINK  = 'link';
    public const MODE_TEXT  = 'text';

    /** The sandbox of every embed frame. */
    public const SANDBOX = 'allow-scripts allow-same-origin allow-presentation';

    /** Class of the frame (and of its box and wrapper, with `__box` / no suffix). */
    public const FRAME_CLASS = 'nowo-wiki-embed__frame';

    /** Classes every embed block carries (the directive card of the wiki plus the embed's own). */
    private const BLOCK_CLASS = 'nowo-md-directive nowo-md-directive--leaf nowo-wiki-directive nowo-wiki-embed';

    /**
     * @param string $mode one of the MODE_* constants
     * @param WikiFilePreviewFrames|null $frames keeps frames past the sanitizer (frame mode; null: link cards)
     */
    public function __construct(
        private string $mode = self::MODE_TEXT,
        private ?WikiFilePreviewFrames $frames = null,
    ) {
    }

    /**
     * Whether the node is an `::embed` checked by {@see WikiEmbedResolver}.
     */
    public static function supports(LeafDirective $node): bool
    {
        return $node->name === EmbedProvider::DIRECTIVE && $node->data->has(WikiEmbedResolver::DATA);
    }

    /**
     * The `<iframe>` of an accepted embed (every value escaped).
     */
    public static function frame(ResolvedEmbed $embed): string
    {
        return '<iframe class="' . self::FRAME_CLASS . '" src="' . DialectRenderer::e($embed->url) . '" title="' . DialectRenderer::e($embed->provider->title)
            . '" sandbox="' . self::SANDBOX . '" allow="fullscreen" referrerpolicy="no-referrer" loading="lazy"></iframe>';
    }

    public function render(LeafDirective $node): string
    {
        $embed = $node->data->get(WikiEmbedResolver::DATA, false);
        if (!$embed instanceof ResolvedEmbed) {
            return $this->block('invalid', '<span class="nowo-wiki-directive__text">' . DialectRenderer::e(self::refusedText($node)) . '</span>');
        }
        if ($this->mode === self::MODE_FRAME && $node->data->get(WikiEmbedResolver::DATA_LINK, false) !== true) {
            $placeholder = $this->frames?->placeholder(self::frame($embed));
            if ($placeholder !== null) {
                return $this->block('frame nowo-wiki-embed--' . $embed->provider->aspectClass(), '<div class="nowo-wiki-embed__box">' . $placeholder . '</div>');
            }
        }
        $title = DialectRenderer::e($embed->provider->title);
        $url   = in_array($this->mode, [self::MODE_FRAME, self::MODE_LINK], true) ? WikiLeafDirectiveRenderer::safeUrl($embed->url) : null;

        return $url === null
            ? $this->block('text', '<span class="nowo-wiki-embed__title">' . $title . '</span>')
            : $this->block('link', '<a class="nowo-wiki-embed__link" href="' . DialectRenderer::e($url) . '" rel="nofollow noopener noreferrer">' . $title . '</a>');
    }

    /**
     * The text of a refused directive: its label, else `embed · provider: <name>` (no other attribute: a refused
     * directive may carry a URL).
     */
    public static function refusedText(LeafDirective $node): string
    {
        $label = trim($node->label);
        if ($label !== '') {
            return $label;
        }
        $provider = trim($node->attributes['provider'] ?? '');

        return $provider !== '' ? EmbedProvider::DIRECTIVE . ' · provider: ' . $provider : EmbedProvider::DIRECTIVE;
    }

    private function block(string $modifier, string $body): string
    {
        return '<div class="' . self::BLOCK_CLASS . ' nowo-wiki-embed--' . $modifier . '" data-directive="' . EmbedProvider::DIRECTIVE . '">' . $body . '</div>';
    }
}
