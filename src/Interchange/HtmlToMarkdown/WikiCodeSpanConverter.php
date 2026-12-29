<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\HtmlToMarkdown;

use League\HTMLToMarkdown\Converter\CodeConverter;
use League\HTMLToMarkdown\ElementInterface;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Markdown\WikiMarkdownRenderer;

use function chr;
use function max;
use function preg_match_all;
use function preg_replace_callback;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Inline `<code>` as a backtick code span (2.16.0, audit ZRR-M1).
 *
 * league/html-to-markdown 5.2.9 (GHSA-pgg8-xfc5-wqqr) writes inline code as raw `<code>…</code>` HTML wherever a
 * non-CommonMark parser could let a `*`, `_` or `~` inside it close emphasis from earlier in the paragraph, or a `](`
 * inside it end the text of the link around it; 5.2.10 adds code with a backtick or an unpaired bracket inside a link. Every pipeline that reads Wiki Markdown (league/commonmark in
 * {@see WikiMarkdownConverter} and {@see WikiMarkdownRenderer},
 * Milkdown in the editor) is CommonMark-compliant, where a code span binds tighter than emphasis and link text and
 * its contents are literal; those pipelines also strip or escape raw HTML, so the raw `<code>` lost the formatting or
 * showed as text. This converter keeps the upstream output everywhere else and writes the span instead of the raw HTML.
 *
 * One upstream case stays raw HTML: code with `]:` in it. Inside a link, or after a `[` at the start of a line,
 * CommonMark reads `[`…`]: …` as a link reference definition (block parsing runs before code spans), which would
 * swallow the paragraph; upstream decides when a `[` comes first, so any such code keeps the upstream output.
 * Code inside `<pre>` is left to the upstream converter (fenced blocks did not change in 5.2.9).
 */
final class WikiCodeSpanConverter extends CodeConverter
{
    private const RAW_CODE_START = '<code>';

    private const RAW_CODE_END = '</code>';

    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);
        $parent   = $element->getParent();
        if ($parent instanceof ElementInterface && $parent->getTagName() === 'pre') {
            return $markdown;
        }

        // Upstream keeps a code span apart from a preceding backslash or backtick with one space
        $prefix = str_starts_with($markdown, ' ') ? ' ' : '';
        $raw    = substr($markdown, strlen($prefix));
        if (!str_starts_with($raw, self::RAW_CODE_START) || !str_ends_with($raw, self::RAW_CODE_END)) {
            return $markdown;
        }

        // RawHtml::fromCode() writes every ASCII punctuation character (`&` included) as a decimal entity, once
        $code = preg_replace_callback(
            '/&#(\d+);/',
            static fn (array $matches): string => chr((int) $matches[1]),
            substr($raw, strlen(self::RAW_CODE_START), -strlen(self::RAW_CODE_END)),
        ) ?? '';
        if ($code === '' || str_contains($code, ']:')) {
            return $markdown;
        }

        return $prefix . self::codeSpan($code);
    }

    /**
     * A CommonMark code span holding the code literally: the fence is one backtick longer than the longest run of
     * backticks inside, so nothing inside closes it, and a space pads code that starts or ends with a backtick or a
     * space (CommonMark strips one space from each side when both are there and the code is not only spaces).
     */
    public static function codeSpan(string $code): string
    {
        $longest = 0;
        if (preg_match_all('/`+/', $code, $runs) > 0) {
            foreach ($runs[0] as $run) {
                $longest = max($longest, strlen($run));
            }
        }
        $fence = str_repeat('`', $longest + 1);

        $first = $code[0];
        $last  = $code[strlen($code) - 1];
        if (trim($code, ' ') !== '' && ($first === '`' || $first === ' ' || $last === '`' || $last === ' ')) {
            $code = ' ' . $code . ' ';
        }

        return $fence . $code . $fence;
    }
}
