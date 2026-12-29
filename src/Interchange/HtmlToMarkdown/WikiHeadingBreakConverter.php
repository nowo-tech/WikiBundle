<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\HtmlToMarkdown;

use League\HTMLToMarkdown\Converter\HardBreakConverter;
use League\HTMLToMarkdown\ElementInterface;

use function in_array;

/**
 * `<br>` inside a heading as a space (2.16.0, audit ZRR-M1).
 *
 * An ATX heading is one line, so since 5.2.9 league/html-to-markdown keeps a line break inside one as raw `<br>`,
 * which the Wiki pipelines strip (`html_input: strip`) or show as text (`escape`, Milkdown). A space keeps all of the
 * text in the one heading (`### Foo Bar` reads back as `<h3>Foo Bar</h3>`); splitting it like 5.2.7 did (`### Foo`
 * then a paragraph `Bar`) moved part of the title out of the heading. Only the visual line break is lost, which ATX
 * headings cannot hold. The implicit id of the heading read back is the slug of the text with that space
 * (`foo-bar`), so {@see WikiHeadingIdConverter::keepDifferentIds()} reads a `<br>` as a space too and keeps an explicit
 * id that differs from it (audit ZRRV-L1). Breaks anywhere else are left to the upstream converter.
 */
final class WikiHeadingBreakConverter extends HardBreakConverter
{
    private const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);

        return $markdown === '<br>' && $this->isInsideHeading($element) ? ' ' : $markdown;
    }

    private function isInsideHeading(ElementInterface $element): bool
    {
        // Headings are blocks: the nearest block around the break says whether it is in one
        $block = $element->getParent();
        while ($block instanceof ElementInterface && !$block->isBlock()) {
            $block = $block->getParent();
        }

        return $block instanceof ElementInterface && in_array($block->getTagName(), self::HEADINGS, true);
    }
}
