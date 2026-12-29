<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\HtmlToMarkdown;

use League\HTMLToMarkdown\Converter\HardBreakConverter;
use League\HTMLToMarkdown\ElementInterface;

use function in_array;

/**
 * `<br>` inside a heading as a space (2.16.0, audit ZRR-M1).
 *
 * An ATX heading is one line, so league/html-to-markdown 5.2.9 keeps a line break inside one as raw `<br>`, which the
 * Wiki pipelines strip (`html_input: strip`) or show as text (`escape`, Milkdown). A space keeps all of the text in the
 * one heading (`### Foo Bar` reads back as `<h3>Foo Bar</h3>`), so the heading, its slug and the links to it survive
 * the round trip; splitting it like 5.2.7 did (`### Foo` then a paragraph `Bar`) moved part of the title out of the
 * heading. Only the visual line break is lost, which ATX headings cannot hold. Breaks anywhere else are left to the
 * upstream converter.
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
        for ($block = $element->getParent(); $block instanceof ElementInterface; $block = $block->getParent()) {
            if (in_array($block->getTagName(), self::HEADINGS, true)) {
                return true;
            }
            if ($block->isBlock()) {
                return false;
            }
        }

        return false;
    }
}
