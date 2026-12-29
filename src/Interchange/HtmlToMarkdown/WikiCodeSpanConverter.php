<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\HtmlToMarkdown;

use League\HTMLToMarkdown\Converter\CodeConverter;
use League\HTMLToMarkdown\ElementInterface;
use League\HTMLToMarkdown\PrecedingMarkdown;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Markdown\WikiMarkdownRenderer;

use function chr;
use function is_string;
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
 * Inline `<code>` as a backtick code span (2.16.0, audits ZRR-M1 and ZRRV-L2).
 *
 * Since 5.2.8 (GHSA-26v6-c5gq-m3jr) league/html-to-markdown writes inline code as raw `<code>…</code>` HTML wherever
 * some non-CommonMark parser would not read a code span reliably: code with `~~` in it, right after a URL, made only of
 * spaces or tabs, with more than 31 backticks in a row or with U+2028 / U+0085 in it. 5.2.9 (GHSA-pgg8-xfc5-wqqr) adds
 * code with `*`, `_` or `~` that could close emphasis from earlier in the paragraph, or with `](` inside a link; 5.2.10
 * adds code with a backtick or an unpaired bracket inside a link. Every pipeline that reads Wiki Markdown
 * (league/commonmark in {@see WikiMarkdownConverter} and {@see WikiMarkdownRenderer}, Milkdown in the editor) is
 * CommonMark / GFM, where a code span binds tighter than emphasis and link text and its contents are literal; those
 * pipelines also strip or escape raw HTML, so the raw `<code>` lost the formatting or showed as text. This converter
 * keeps the upstream output wherever it is a code span and replaces every inline raw-code fallback with a span. Wiki
 * Markdown (exports included) is CommonMark / GFM.
 *
 * One upstream case stays raw HTML: code with `]:` in it inside a link, or after a `[` earlier on the line (upstream's
 * own condition). CommonMark reads `[`…`]: …` at the start of a line as a link reference definition (block parsing
 * runs before code spans), which would swallow the paragraph.
 * Code inside `<pre>` is left to the upstream converter (fenced blocks are unaffected).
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
        if ($code === '' || (str_contains($code, ']:') && $this->mightBeDefinition($element))) {
            return $markdown;
        }

        return $prefix . self::codeSpan($code);
    }

    /**
     * Upstream's condition for a link reference definition: inside a link, or with a `[` among the delimiters already
     * output on the line.
     */
    private function mightBeDefinition(ElementInterface $element): bool
    {
        $delimiters = $this->config?->getOption(PrecedingMarkdown::DELIMITERS);

        return $element->isDescendantOf('a') || (is_string($delimiters) && str_contains($delimiters, '['));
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
