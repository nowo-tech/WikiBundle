<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange\HtmlToMarkdown;

use Nowo\WikiBundle\Interchange\HtmlToMarkdown\WikiCodeSpanConverter;
use Nowo\WikiBundle\Interchange\HtmlToMarkdown\WikiHeadingBreakConverter;
use Nowo\WikiBundle\Interchange\HtmlToMarkdown\WikiHeadingIdConverter;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Markdown\WikiMarkdownRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const ENT_HTML5;
use const ENT_NOQUOTES;
use const ENT_QUOTES;

/**
 * 2.16.0 (audit ZRR-M1): with league/html-to-markdown 5.2.9, inline code and breaks in headings still round-trip
 * through both Wiki Markdown pipelines, and a code span stays literal text.
 */
#[CoversClass(WikiCodeSpanConverter::class)]
#[CoversClass(WikiHeadingBreakConverter::class)]
final class WikiCodeSpanConverterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function roundTripProvider(): iterable
    {
        yield 'code after bold with an asterisk' => [
            '<p><strong>Note:</strong> <code>*args</code></p>',
            '**Note:** `*args`',
            '<p><strong>Note:</strong> <code>*args</code></p>',
        ];
        yield 'code with tildes after strikethrough' => [
            '<p><s>old</s> <code>~x~</code></p>',
            '~~old~~ `~x~`',
            '<p><del>old</del> <code>~x~</code></p>',
        ];
        yield 'code with ]( inside a link' => [
            '<p><a href="/u">see <code>a](b</code></a></p>',
            '[see `a](b`](/u)',
            '<p><a href="/u">see <code>a](b</code></a></p>',
        ];
        yield 'break inside an ATX heading' => [
            '<h3>Foo<br>Bar</h3>',
            '### Foo Bar',
            '<h3>Foo Bar</h3>',
        ];
        yield 'break at the end of a heading' => [
            '<h2>Foo<br></h2>',
            '## Foo',
            '<h2>Foo</h2>',
        ];
        yield 'code with an unpaired bracket inside a link' => [
            '<p><a href="/u">see <code>a[0</code></a></p>',
            '[see `a[0`](/u)',
            '<p><a href="/u">see <code>a[0</code></a></p>',
        ];
        yield 'code with a backtick inside a link' => [
            '<p><a href="/u">see <code>a`b</code></a></p>',
            '[see ``a`b``](/u)',
            '<p><a href="/u">see <code>a`b</code></a></p>',
        ];
        yield 'code made only of a space' => [
            '<p><code> </code> and <code>~~</code></p>',
            '` ` and `~~`',
            '<p><code> </code> and <code>~~</code></p>',
        ];
    }

    #[DataProvider('roundTripProvider')]
    public function testRoundTripThroughBothPipelines(string $html, string $markdown, string $expected): void
    {
        foreach ([false, true] as $dialect) {
            $converter = new WikiMarkdownConverter($dialect);
            $written   = $converter->htmlToMarkdown($html);

            self::assertSame($markdown, $written);
            self::assertStringNotContainsString('<code>', $written);
            self::assertStringNotContainsString('<br>', $written);
            self::assertSame($expected, $converter->markdownToHtml($written));
            self::assertSame($expected, (new WikiMarkdownRenderer())->render($written));
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostileCodeProvider(): iterable
    {
        yield 'emphasis delimiters' => ['**bold** and *it*', '**bold** and *it*'];
        yield 'link breakout' => ['](javascript:alert(1))', '](javascript:alert(1))'];
        yield 'nested link' => ['[a](javascript:b)', '[a](javascript:b)'];
        yield 'backticks' => ['`a`` ```b', '`a`` ```b'];
        yield 'leading and trailing backtick' => ['`x`', '`x`'];
        yield 'script tag' => ['<script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;'];
        yield 'image with handler' => ['<img src=x onerror=alert(1)>', '&lt;img src=x onerror=alert(1)&gt;'];
    }

    #[DataProvider('hostileCodeProvider')]
    public function testHostileCodeStaysLiteralInsideCode(string $code, string $rendered): void
    {
        $encoded  = htmlspecialchars($code, ENT_QUOTES | ENT_HTML5);
        $html     = '<p><em>x</em> <a href="/u">see <code>' . $encoded . '</code> more</a> <strong>b</strong></p>';
        $expected = '<p><em>x</em> <a href="/u">see <code>' . $rendered . '</code> more</a> <strong>b</strong></p>';

        foreach ([false, true] as $dialect) {
            $converter = new WikiMarkdownConverter($dialect);
            $markdown  = $converter->htmlToMarkdown($html);

            self::assertStringNotContainsString('<code>', $markdown);
            self::assertSame($expected, $converter->markdownToHtml($markdown));
            self::assertSame($expected, (new WikiMarkdownRenderer())->render($markdown));
        }
    }

    public function testCodeWithDefinitionMarkerStaysRawHtml(): void
    {
        // At the start of a paragraph, [`x]: /evil`](/u) would be read as a link reference definition
        $markdown = (new WikiMarkdownConverter())->htmlToMarkdown('<p><a href="/u"><code>x]: /evil</code></a></p>');

        self::assertStringStartsWith('[<code>', $markdown);
        self::assertSame('<p><a href="/u">x]: /evil</a></p>', (new WikiMarkdownConverter())->markdownToHtml($markdown));
    }

    public function testCodeInsidePreStaysFenced(): void
    {
        $converter = new WikiMarkdownConverter();
        $markdown  = $converter->htmlToMarkdown('<pre><code>a *b* ~c~ ](x) `d`</code></pre>');

        self::assertSame("```\na *b* ~c~ ](x) `d`\n```", $markdown);
        self::assertSame("<pre><code>a *b* ~c~ ](x) `d`\n</code></pre>", $converter->markdownToHtml($markdown));
    }

    public function testBackslashBeforeCodeKeepsTheUpstreamSpace(): void
    {
        $converter = new WikiMarkdownConverter();
        $markdown  = $converter->htmlToMarkdown('<p><strong>a</strong>\\<code>*x*</code></p>');

        self::assertStringNotContainsString('<code>', $markdown);
        self::assertStringContainsString('<code>*x*</code>', $converter->markdownToHtml($markdown));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function codeSpanProvider(): iterable
    {
        yield 'plain' => ['a', '`a`'];
        yield 'inner backtick' => ['a`b', '``a`b``'];
        yield 'longest run wins' => ['a` ``b', '```a` ``b```'];
        yield 'leading backtick' => ['`a', '`` `a ``'];
        yield 'trailing backtick' => ['a`', '`` a` ``'];
        yield 'leading space' => [' a', '`  a `'];
        yield 'trailing space' => ['a ', '` a  `'];
        yield 'only spaces' => ['  ', '`  `'];
    }

    #[DataProvider('codeSpanProvider')]
    public function testCodeSpan(string $code, string $span): void
    {
        self::assertSame($span, WikiCodeSpanConverter::codeSpan($code));
        self::assertSame('<p><code>' . htmlspecialchars($code, ENT_NOQUOTES) . '</code></p>', (new WikiMarkdownRenderer())->render($span));
    }

    public function testCodeWithDefinitionMarkerOutsideALinkIsASpan(): void
    {
        $converter = new WikiMarkdownConverter();

        self::assertSame('see `x]: /evil`', $converter->htmlToMarkdown('<p>see <code>x]: /evil</code></p>'));
        self::assertSame('\\[a `x]: /evil`', $converter->htmlToMarkdown('<p>[a <code>x]: /evil</code></p>'));
    }

    public function testBreakInsideEmphasisInsideAHeadingIsASpace(): void
    {
        self::assertSame('### **Foo Bar**', (new WikiMarkdownConverter())->htmlToMarkdown('<h3><strong>Foo<br>Bar</strong></h3>'));
    }

    public function testBreakKeptByUpstreamOutsideAHeadingStays(): void
    {
        // Upstream keeps a run of breaks inside emphasis as HTML (5.2.6); the walk ends at the paragraph.
        self::assertSame('**a<br><br>b**', (new WikiMarkdownConverter())->htmlToMarkdown('<p><strong>a<br><br>b</strong></p>'));
    }

    public function testExplicitHeadingIdSurvivesABreakInTheHeading(): void
    {
        // Audit ZRRV-L1: `Foo<br>Bar` is read back as `Foo Bar` (slug `foo-bar`), so an id made from `FooBar` is kept.
        $html = WikiHeadingIdConverter::keepDifferentIds('<h2 id="nowo-h-foobar">Foo<br>Bar</h2><h2 id="nowo-h-foo-bar">Foo<br>Bar</h2>');

        self::assertSame('<h2 id="nowo-h-foobar">Foo<br>Bar</h2><h2>Foo<br>Bar</h2>', $html);
        self::assertSame("## Foo Bar {#foobar}\n\n## Foo Bar", (new WikiMarkdownConverter(true))->htmlToMarkdown($html));
    }

    public function testBreakOutsideHeadingIsUpstream(): void
    {
        self::assertSame("a\nb", (new WikiMarkdownConverter())->htmlToMarkdown('<p>a<br>b</p>'));
    }
}
