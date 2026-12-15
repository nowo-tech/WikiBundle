<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange\Json;

use Nowo\WikiBundle\Interchange\Json\WikiJsonLinkMap;
use Nowo\WikiBundle\Interchange\Json\WikiProseMirrorMarkdownWriter;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class WikiProseMirrorMarkdownWriterTest extends TestCase
{
    private const ATTACHMENT = '11111111-2222-4333-8444-555555555555';

    /**
     * @return iterable<string, array{list<array<mixed>>, string}>
     */
    public static function documents(): iterable
    {
        $t = static fn (string $text, array $marks = []): array => ['type' => 'text', 'text' => $text] + ($marks === [] ? [] : ['marks' => $marks]);
        $p = static fn (array ...$content): array => ['type' => 'paragraph', 'content' => $content];

        yield 'paragraphs and marks' => [[
            $p($t('Plain '), $t('bold', [['type' => 'strong']]), $t(' '), $t('it', [['type' => 'em']]), $t(' '), $t('gone', [['type' => 'strikethrough']]), $t(' '), $t('x', [['type' => 'highlight'], ['type' => 'underline']]), $t(' '), $t('a`b', [['type' => 'code_inline']])),
            $p($t('two', [['type' => 'strong']]), $t(' runs', [['type' => 'strong']])),
            $p($t(' padded ', [['type' => 'em']])),
            $p($t('', [['type' => 'code_inline']])),
            $p($t('`edge`', [['type' => 'code_inline']])),
        ], "Plain **bold** *it* ~~gone~~ x ``a`b``\n\n**two runs**\n\n*padded*\n\n`` `edge` ``"];

        yield 'escaping and line starts' => [[
            $p($t('# not a heading')),
            $p($t('- not a list'), ['type' => 'hard_break'], $t('1. nor this'), ['type' => 'br'], $t('   + nor this')),
            $p($t('<script>alert(1)</script> [x](javascript:y) *a* _b_ `c` | ~ & {#id} !')),
            $p($t("multi\nline")),
        ], "\\# not a heading\n\n\\- not a list\\\n1\\. nor this\\\n\\+ nor this\n\n\\<script\\>alert(1)\\</script\\> \\[x\\](javascript:y) \\*a\\* \\_b\\_ \\`c\\` \\| \\~ \\& \\{\\#id\\} \\!\n\nmulti line"];

        yield 'headings' => [[
            ['type' => 'heading', 'attrs' => ['level' => 9], 'content' => [$t('Six')]],
            ['type' => 'heading', 'attrs' => ['level' => 'x'], 'content' => [$t('One'), ['type' => 'hard_break'], $t('line')]],
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => []],
        ], "###### Six\n\n# One line"];

        yield 'lists' => [[
            ['type' => 'bullet_list', 'content' => [
                ['type' => 'list_item', 'content' => [$p($t('one')), ['type' => 'bullet_list', 'content' => [['type' => 'list_item', 'content' => [$p($t('nested'))]]]]]],
                ['type' => 'list_item', 'content' => []],
            ]],
            ['type' => 'ordered_list', 'attrs' => ['order' => 3], 'content' => [['type' => 'list_item', 'content' => [$p($t('three'))]], ['type' => 'list_item', 'content' => [$p($t('four'))]]]],
            ['type' => 'ordered_list', 'attrs' => ['order' => -1], 'content' => [['type' => 'list_item', 'content' => [$p($t('one'))]]]],
            ['type' => 'checkbox_list', 'content' => [
                ['type' => 'checkbox_item', 'attrs' => ['checked' => true], 'content' => [$p($t('done'))]],
                ['type' => 'checkbox_item', 'content' => [$p($t('todo'))]],
            ]],
        ], "- one\n\n  - nested\n-\n\n3. three\n4. four\n\n1. one\n\n- [x] done\n- [ ] todo"];

        yield 'blocks' => [[
            ['type' => 'blockquote', 'content' => [$p($t('quoted')), $p($t('again'))]],
            ['type' => 'notice', 'attrs' => ['style' => 'info'], 'content' => [$p($t('note'))]],
            ['type' => 'blockquote', 'content' => []],
            ['type' => 'code_block', 'attrs' => ['language' => 'php'], 'content' => [$t("echo '```';\n<b>")]],
            ['type' => 'code_fence', 'attrs' => ['language' => 'bad lang!'], 'content' => [$t('x')]],
            ['type' => 'hr'],
            ['type' => 'horizontal_rule'],
        ], "> quoted\n>\n> again\n\n> note\n\n````php\necho '```';\n<b>\n````\n\n```\nx\n```\n\n---\n\n---"];

        yield 'tables' => [[
            ['type' => 'table', 'content' => [
                ['type' => 'tr', 'content' => [['type' => 'th', 'content' => [$p($t('A'))]], ['type' => 'th', 'content' => [$p($t('B'))]]]],
                ['type' => 'tr', 'content' => [['type' => 'td', 'content' => [$p($t('a|b')), $p($t('c', [['type' => 'code_inline']]), $t('|'))]]]],
                ['type' => 'tr', 'content' => []],
            ]],
            ['type' => 'table', 'content' => []],
        ], "| A | B |\n| --- | --- |\n| a\\|b `c`\\| |  |"];

        yield 'links, images and unknown nodes' => [[
            $p(
                $t('ext', [['type' => 'link', 'attrs' => ['href' => 'https://example.test/a<c>\\']]]),
                $t(' '),
                $t('space', [['type' => 'link', 'attrs' => ['href' => ' https://example.test/x ']]]),
                $t(' '),
                $t('blank', [['type' => 'link', 'attrs' => ['href' => 'https://example.test/a b']]]),
                $t(' '),
                $t('mail', [['type' => 'link', 'attrs' => ['href' => 'mailto:x@example.test']]]),
                $t(' '),
                $t('bad', [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]),
                $t(' '),
                $t('page', [['type' => 'link', 'attrs' => ['href' => '/doc/intro-AbCdEf1234#h']]]),
                $t(' '),
                $t('gone', [['type' => 'link', 'attrs' => ['href' => '/doc/other-ZzZzZz9999']]]),
                $t(' '),
                $t('file', [['type' => 'strong'], ['type' => 'link', 'attrs' => ['href' => '/api/attachments.redirect?id=' . self::ATTACHMENT]]]),
                $t(' '),
                $t('nolink', [['type' => 'link']]),
            ),
            $p(['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . self::ATTACHMENT, 'alt' => 'Logo [1]']], ['type' => 'image', 'attrs' => ['src' => 'https://cdn.example.test/i.png']], ['type' => 'image', 'attrs' => ['src' => 'data:image/png;base64,AAA', 'alt' => 'inline']], ['type' => 'image', 'attrs' => ['src' => 'mailto:x@example.test']]),
            ['type' => 'image', 'attrs' => ['src' => 'https://cdn.example.test/block.png', 'alt' => 'block']],
            ['type' => 'attachment', 'attrs' => ['href' => '/api/attachments.redirect?id=' . self::ATTACHMENT, 'title' => 'spec.pdf']],
            ['type' => 'attachment', 'attrs' => ['href' => '/api/attachments.redirect?id=11111111-2222-4333-8444-999999999999', 'name' => 'other.pdf']],
            ['type' => 'attachment', 'attrs' => []],
            ['type' => 'embed', 'attrs' => ['href' => 'https://video.example.test/v']],
            ['type' => 'embed', 'attrs' => ['href' => 'javascript:alert(1)']],
            $p(['type' => 'mention', 'attrs' => ['label' => 'ann_b']], $t(' '), ['type' => 'mention', 'content' => [$t('bob')]], $t(' '), ['type' => 'emoji', 'content' => [$t('ok')]]),
            ['type' => 'math_block', 'content' => [$t('x^2')]],
            ['type' => 'container', 'content' => [['type' => 'mystery', 'content' => [$p($t('kept'))]]]],
            ['type' => 'list_item', 'content' => [$p($t('loose item'))]],
            $t('bare text'),
            'not a node',
            ['type' => 'paragraph', 'content' => 'not a list'],
            ['type' => 'paragraph', 'content' => [$t('')]],
        ], "[ext](<https://example.test/a%3Cc%3E%5C>) [space](<https://example.test/x>) blank [mail](<mailto:x@example.test>) bad [page](</wiki/pages/intro>) gone [**file**](</files/1>) nolink\n\n![Logo \\[1\\]](</files/1>)![](<https://cdn.example.test/i.png>)inline\n\n![block](<https://cdn.example.test/block.png>)\n\n[spec.pdf](</files/1>)\n\nother.pdf\n\nfile\n\n[https://video.example.test/v](<https://video.example.test/v>)\n\n@ann\\_b @bob ok\n\nx^2\n\nkept\n\nloose item\n\nbare text"];
    }

    /**
     * @param list<array<mixed>> $content
     */
    #[DataProvider('documents')]
    public function testWritesMarkdown(array $content, string $expected): void
    {
        $links = new WikiJsonLinkMap(['AbCdEf1234' => '/wiki/pages/intro'], [self::ATTACHMENT => '/files/1']);

        self::assertSame($expected, (new WikiProseMirrorMarkdownWriter())->write(['type' => 'doc', 'content' => $content], $links));
    }

    public function testDeepNestingIsWrittenAsPlainText(): void
    {
        $node = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'bottom *x*']]];
        for ($i = 0; $i < WikiProseMirrorMarkdownWriter::MAX_DEPTH + 5; ++$i) {
            $node = ['type' => 'blockquote', 'content' => [$node]];
        }

        $markdown = (new WikiProseMirrorMarkdownWriter())->write(['type' => 'doc', 'content' => [$node]], new WikiJsonLinkMap());

        self::assertStringEndsWith('> bottom \\*x\\*', $markdown);
        self::assertSame(WikiProseMirrorMarkdownWriter::MAX_DEPTH, substr_count(explode("\n", $markdown)[0], '>'));
    }

    public function testFindsTheAttachmentIds(): void
    {
        $second = '11111111-2222-4333-8444-666666666666';
        $doc    = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'image', 'attrs' => ['src' => 'https://wiki.example.test/api/attachments.redirect?id=' . self::ATTACHMENT]],
                ['type' => 'text', 'text' => 'a', 'marks' => [['type' => 'link', 'attrs' => ['href' => '/api/attachments.redirect?x=1&id=' . $second . '#top']]]],
                ['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . self::ATTACHMENT]],
                ['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=not-a-uuid']],
            ]],
        ]];

        self::assertSame([self::ATTACHMENT, $second], (new WikiProseMirrorMarkdownWriter())->attachmentIds($doc));
    }

    public function testTheMarkdownRendersSafely(): void
    {
        $doc  = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '<img src=x onerror=alert(1)> ' . str_repeat('[', 3)]]]]];
        $html = (new WikiMarkdownConverter())->markdownToHtml((new WikiProseMirrorMarkdownWriter())->write($doc, new WikiJsonLinkMap()));

        self::assertSame('<p>&lt;img src=x onerror=alert(1)&gt; [[[</p>', $html);
    }

    public function testWithAttachmentsKeepsThePages(): void
    {
        $map = (new WikiJsonLinkMap(['a' => '/p']))->withAttachments(['b' => '/f']);

        self::assertSame([['a' => '/p'], ['b' => '/f']], [$map->pages, $map->attachments]);
    }
}
