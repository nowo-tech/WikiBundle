<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

use Nowo\WikiBundle\Interchange\WikiInterchangeException;

use function array_is_list;
use function array_key_last;
use function array_slice;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function min;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function trim;

/**
 * 2.11.0: writes the ProseMirror document of a JSON outline export as GitHub-flavoured Markdown, which the import then
 * stores as Markdown or converts to HTML through the wiki's own pipeline (raw HTML stripped, unsafe links dropped, the
 * page sanitizer). Never fails a page: a node it does not know keeps its text.
 *
 * Nodes: paragraph, heading, bullet / ordered / checkbox lists, code_block / code_fence, blockquote, notice (as a
 * quote), hr, table / tr / th / td, image, attachment, embed (as a link), hard_break, mention (as `@name`). Marks:
 * strong, em, strikethrough, code_inline, link; highlight and underline keep their text (Markdown has neither).
 *
 * Every text is escaped, so a document cannot write Markdown or HTML of its own. Links: internal document links
 * (`/doc/<slug>-<urlId>`) and attachment URLs (`/api/attachments.redirect?id=<id>`) only through the
 * {@see WikiJsonLinkMap} (unresolved: the text alone); other links only with an `http`, `https` or `mailto` scheme
 * (images: `http` and `https`). Nesting deeper than {@see self::MAX_DEPTH} is written as plain text. Stateless.
 */
final readonly class WikiProseMirrorMarkdownWriter
{
    /** Deepest block nesting written with its structure; below it, plain text. */
    public const MAX_DEPTH = 64;

    /** An attachment URL of the export: `/api/attachments.redirect?id=<uuid>` (relative or on any host). */
    private const ATTACHMENT_URL = '#^(?:https?://[^/\s]+)?/api/attachments\.redirect\?(?:[^\#\s]*&)?id=([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})(?:[&\#]|$)#D';

    /** An internal document link of the export: `/doc/<slug>-<urlId>` (relative or on any host). */
    private const DOCUMENT_URL = '#^(?:https?://[^/\s]+)?/doc/(?:[^/?\#\s]*-)?([A-Za-z0-9]{10})(?:[/?\#]|$)#D';

    /** Nodes written inside a line. */
    private const INLINE = ['text', 'hard_break', 'br', 'image', 'mention', 'emoji'];

    /**
     * The Markdown of a ProseMirror document.
     *
     * @param array<mixed> $document ProseMirror document (`{type: doc, content: [...]}`)
     * @param WikiJsonLinkMap $links where internal links and attachments go, and the most bytes the Markdown may take
     *
     * @throws WikiInterchangeException as soon as the Markdown being built passes
     *                                  {@see WikiJsonLinkMap::$maxBytes}
     *                                  (audit ZKU-L-1: nested lists repeat their indentation on every line, so the
     *                                  output can be many times its JSON; it is never built whole first)
     */
    public function write(array $document, WikiJsonLinkMap $links): string
    {
        return trim($this->blocks($this->children($document), $links->withBudget(), 0));
    }

    /**
     * The export attachment ids a document points at (images, attachment nodes, links), in order, once each.
     *
     * @param array<mixed> $document ProseMirror document
     *
     * @return list<string>
     */
    public function attachmentIds(array $document): array
    {
        /** @var array<string, true> $ids */
        $ids   = [];
        $stack = [$document];
        while ($stack !== []) {
            $node = array_pop($stack);
            $urls = [self::attrs($node)['src'] ?? null, self::attrs($node)['href'] ?? null];
            foreach ($this->marks($node) as $mark) {
                $urls[] = self::attrs($mark)['href'] ?? null;
            }
            foreach ($urls as $url) {
                if (is_string($url) && preg_match(self::ATTACHMENT_URL, $url, $m) === 1) {
                    // Keyed: a document with thousands of references stays linear (audit ZKU-L-2).
                    $ids[$m[1]] = true;
                }
            }
            foreach (array_reverse($this->children($node)) as $child) {
                $stack[] = $child;
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    /**
     * @param list<array<mixed>> $nodes
     */
    private function blocks(array $nodes, WikiJsonLinkMap $links, int $depth): string
    {
        $out    = [];
        $size   = 0;
        $inline = [];
        foreach ($nodes as $node) {
            if (in_array($this->type($node), self::INLINE, true)) {
                $inline[] = $node;

                continue;
            }
            if ($inline !== []) {
                $out[] = $this->paragraph($this->inline($inline, $links));
                $size += $this->hold($links, $out[array_key_last($out)]);
                $inline = [];
            }
            $out[] = $this->block($node, $links, $depth);
            $size += $this->hold($links, $out[array_key_last($out)]);
        }
        if ($inline !== []) {
            $out[] = $this->paragraph($this->inline($inline, $links));
            $size += $this->hold($links, $out[array_key_last($out)]);
        }
        $links->budget?->release($size);

        return implode("\n\n", array_filter($out, static fn (string $block): bool => trim($block) !== ''));
    }

    /**
     * @param array<mixed> $node
     */
    private function block(array $node, WikiJsonLinkMap $links, int $depth): string
    {
        $content = $this->children($node);
        if ($depth >= self::MAX_DEPTH) {
            return $this->paragraph($this->escape($this->plainText($node)));
        }

        return match ($this->type($node)) {
            'paragraph'                => $this->paragraph($this->inline($content, $links)),
            'heading'                  => $this->heading($node, $links),
            'bullet_list'              => $this->items($content, $links, $depth, static fn (): string => '- '),
            'ordered_list'             => $this->orderedList($node, $links, $depth),
            'checkbox_list'            => $this->items($content, $links, $depth, static fn (array $item): string => (self::attrs($item)['checked'] ?? false) === true ? '- [x] ' : '- [ ] '),
            'blockquote', 'notice'     => $this->quote($this->blocks($content, $links, $depth + 1)),
            'code_block', 'code_fence' => $this->fence($node, $links),
            'hr', 'horizontal_rule'    => '---',
            'table'                    => $this->table($content, $links, $depth),
            'attachment'               => $this->paragraph($this->inlineNode($node, $links)),
            'embed'                    => $this->embed($node),
            default                    => $this->blocks($content, $links, $depth + 1),
        };
    }

    /**
     * @param array<mixed> $node
     */
    private function heading(array $node, WikiJsonLinkMap $links): string
    {
        $level = self::attrs($node)['level'] ?? 1;
        $text  = trim(str_replace("\\\n", ' ', $this->inline($this->children($node), $links)));

        return $text === '' ? '' : str_repeat('#', is_int($level) ? max(1, min(6, $level)) : 1) . ' ' . $text;
    }

    /**
     * @param array<mixed> $node
     */
    private function orderedList(array $node, WikiJsonLinkMap $links, int $depth): string
    {
        $start = self::attrs($node)['order'] ?? 1;
        $start = is_int($start) && $start >= 0 && $start < 1000000000 ? $start : 1;

        return $this->items($this->children($node), $links, $depth, static fn (array $item, int $index): string => ($start + $index) . '. ');
    }

    /**
     * @param list<array<mixed>> $items
     * @param callable(array<mixed>, int): string $marker
     */
    private function items(array $items, WikiJsonLinkMap $links, int $depth, callable $marker): string
    {
        $out  = [];
        $size = 0;
        foreach ($items as $index => $item) {
            $prefix = $marker($item, $index);
            $lines  = explode("\n", $this->blocks($this->children($item), $links, $depth + 1));
            $pad    = str_repeat(' ', strlen($prefix));
            $text   = [rtrim($prefix . $lines[0])];
            foreach (array_slice($lines, 1) as $line) {
                $text[] = $line === '' ? '' : $pad . $line;
            }
            $out[] = implode("\n", $text);
            $size += $this->hold($links, $out[array_key_last($out)]);
        }
        $links->budget?->release($size);

        return implode("\n", $out);
    }

    /**
     * @param list<array<mixed>> $rows
     */
    private function table(array $rows, WikiJsonLinkMap $links, int $depth): string
    {
        $grid  = [];
        $sizes = [];
        $size  = 0;
        foreach ($rows as $row) {
            $cells     = [];
            $cellsSize = 0;
            foreach ($this->children($row) as $cell) {
                $text    = trim((string) preg_replace('/\s*\\\\?\n\s*/', ' ', $this->blocks($this->children($cell), $links, $depth + 1)));
                $cells[] = (string) preg_replace('/(?<!\\\\)\|/', '\\|', $text);
                $cellsSize += $this->hold($links, $cells[array_key_last($cells)]);
            }
            if ($cells !== []) {
                $grid[]  = $cells;
                $sizes[] = $cellsSize;
            }
        }
        if ($grid === []) {
            return '';
        }

        $columns = max(array_map(count(...), $grid));
        $lines   = [];
        foreach ($grid as $index => $cells) {
            // Empty cells padded to the widest row: 4 bytes each, counted too.
            $lines[] = '| ' . implode(' | ', [...$cells, ...array_fill(0, $columns - count($cells), '')]) . ' |';
            $size += $this->hold($links, $lines[array_key_last($lines)]);
            $links->budget?->release($sizes[$index]); // the cells are in the line now
            if ($index === 0) {
                $lines[] = '|' . str_repeat(' --- |', $columns);
                $size += $this->hold($links, $lines[array_key_last($lines)]);
            }
        }
        $links->budget?->release($size);

        return implode("\n", $lines);
    }

    /**
     * @param array<mixed> $node
     */
    private function embed(array $node): string
    {
        $url = $this->externalUrl(self::attrs($node)['href'] ?? null, false);

        return $url === null ? '' : '[' . $this->escape($url) . '](' . $this->destination($url) . ')';
    }

    /**
     * @param list<array<mixed>> $nodes
     */
    private function inline(array $nodes, WikiJsonLinkMap $links): string
    {
        // Adjacent texts with the same marks are one run, so their delimiters never touch (`**a****b**`). Audit ZKU-v-3:
        // a run's texts are collected and joined once (repeated concatenation was quadratic), and charged as they come.
        $merged  = [];
        $pieces  = [];
        $marks   = null;
        $pending = 0;
        foreach ($nodes as $node) {
            $last = array_key_last($merged);
            if ($this->type($node) === 'text') {
                $text = $this->text($node);
                $pending += strlen($text);
                $links->budget?->add(strlen($text));
                $nodeMarks = json_encode($this->marks($node));
                if ($last !== null && isset($pieces[$last]) && $nodeMarks === $marks) {
                    $pieces[$last][] = $text;

                    continue;
                }
                $marks                           = $nodeMarks;
                $merged[]                        = $node;
                $pieces[array_key_last($merged)] = [$text];

                continue;
            }
            $marks    = null;
            $merged[] = $node;
        }
        foreach ($pieces as $index => $texts) {
            $merged[$index]['text'] = implode('', $texts);
        }
        unset($pieces);
        $links->budget?->release($pending);

        $out = '';
        foreach ($merged as $node) {
            $part = $this->inlineNode($node, $links);
            $out .= $part;
            $links->budget?->add(strlen($part));
        }
        $links->budget?->release(strlen($out));

        return $out;
    }

    /**
     * @param array<mixed> $node
     */
    private function inlineNode(array $node, WikiJsonLinkMap $links): string
    {
        $attrs = self::attrs($node);

        return match ($this->type($node)) {
            'text'             => $this->marked($node, $links),
            'hard_break', 'br' => "\\\n",
            'image'            => $this->image($attrs, $links),
            'attachment'       => $this->link($this->string($attrs['title'] ?? null) ?? $this->string($attrs['name'] ?? null) ?? 'file', $attrs['href'] ?? null, $links),
            'mention'          => '@' . $this->escape($this->string($attrs['label'] ?? null) ?? $this->plainText($node)),
            default            => $this->inline($this->children($node), $links),
        };
    }

    /**
     * @param array<mixed> $attrs
     */
    private function image(array $attrs, WikiJsonLinkMap $links): string
    {
        $alt = $this->escape($this->string($attrs['alt'] ?? null) ?? '');
        $url = $this->url($attrs['src'] ?? null, $links, true);

        return $url === null ? $alt : '![' . $alt . '](' . $this->destination($url) . ')';
    }

    private function link(string $text, mixed $href, WikiJsonLinkMap $links): string
    {
        $url = $this->url($href, $links, false);

        return $url === null ? $this->escape($text) : '[' . $this->escape($text) . '](' . $this->destination($url) . ')';
    }

    /**
     * A text node with its marks.
     *
     * @param array<mixed> $node
     */
    private function marked(array $node, WikiJsonLinkMap $links): string
    {
        $text = $this->text($node);
        // Audit ZKU-v-2: a text over the limit is refused before any copy of it (escaping, code spans).
        $links->budget?->assertFits(strlen($text));
        $marks = $this->marks($node);
        $types = array_map($this->type(...), $marks);
        $body  = in_array('code_inline', $types, true) || in_array('code', $types, true) ? $this->codeSpan($text) : $this->escape($text);

        if (preg_match('/^(\s*)(.*?)(\s*)$/su', $body, $m) !== 1 || $m[2] === '') {
            return $body;
        }
        [, $lead, $core, $trail] = $m;

        foreach (['strikethrough' => '~~', 'strike' => '~~', 'em' => '*', 'italic' => '*', 'strong' => '**', 'bold' => '**'] as $type => $delimiter) {
            if (in_array($type, $types, true)) {
                $core = $delimiter . $core . $delimiter;
            }
        }
        foreach ($marks as $mark) {
            if ($this->type($mark) === 'link') {
                $url = $this->url(self::attrs($mark)['href'] ?? null, $links, false);
                if ($url !== null) {
                    $core = '[' . $core . '](' . $this->destination($url) . ')';
                }

                break;
            }
        }

        return $lead . $core . $trail;
    }

    /**
     * Where a link or image of the document goes: an imported document, a stored attachment or an external URL.
     */
    private function url(mixed $href, WikiJsonLinkMap $links, bool $image): ?string
    {
        if (!is_string($href)) {
            return null;
        }
        $href = trim($href);
        if (preg_match(self::ATTACHMENT_URL, $href, $m) === 1) {
            return $links->attachments[$m[1]] ?? null;
        }
        if (preg_match(self::DOCUMENT_URL, $href, $m) === 1) {
            return $links->pages[$m[1]] ?? null;
        }

        return $this->externalUrl($href, $image);
    }

    private function externalUrl(mixed $href, bool $image): ?string
    {
        if (!is_string($href) || preg_match('/[\x00-\x20\x7F]/', $href) === 1) {
            return null;
        }

        return preg_match($image ? '#^https?://[^/]#i' : '#^(?:https?://[^/]|mailto:[^/])#i', $href) === 1 ? $href : null;
    }

    /**
     * Counts a part just built against the document's budget (audit ZKU-L-1) and returns its size plus a separator.
     *
     * @throws WikiInterchangeException as soon as the document is over the limit
     */
    private function hold(WikiJsonLinkMap $links, string $part): int
    {
        $bytes = strlen($part) + 2;
        $links->budget?->add($bytes);

        return $bytes;
    }

    /** A link destination in angle brackets: nothing in it can end it or start a new construct. */
    private function destination(string $url): string
    {
        return '<' . str_replace(['\\', '<', '>', ' ', "\n", "\r"], ['%5C', '%3C', '%3E', '%20', '', ''], $url) . '>';
    }

    /**
     * One paragraph: no line may start a block of its own (heading, list, quote, rule, code, directive).
     */
    private function paragraph(string $text): string
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line    = (string) preg_replace('/^[ \t]+/', '', $line);
            $line    = (string) preg_replace('/^([+=:-])/', '\\\\$1', $line);
            $lines[] = (string) preg_replace('/^(\d{1,9})([.)])/', '$1\\\\$2', $line);
        }

        return trim(implode("\n", $lines));
    }

    private function quote(string $text): string
    {
        if (trim($text) === '') {
            return '';
        }

        return implode("\n", array_map(static fn (string $line): string => $line === '' ? '>' : '> ' . $line, explode("\n", $text)));
    }

    /**
     * @param array<mixed> $node
     */
    private function fence(array $node, WikiJsonLinkMap $links): string
    {
        $text = $this->plainText($node, '');
        $links->budget?->assertFits(strlen($text));
        $text     = str_replace("\r", '', $text);
        $language = $this->string(self::attrs($node)['language'] ?? null) ?? '';
        $language = preg_match('/^[A-Za-z0-9_+#.-]{1,30}$/D', $language) === 1 ? $language : '';
        $fence    = str_repeat('`', max(3, $this->longestBacktickRun($text) + 1));

        return $fence . $language . "\n" . $text . "\n" . $fence;
    }

    private function codeSpan(string $text): string
    {
        $text = str_replace(["\r\n", "\n", "\r"], ' ', $text);
        if ($text === '') {
            return '';
        }
        $ticks = str_repeat('`', $this->longestBacktickRun($text) + 1);
        $pad   = str_starts_with($text, '`') || str_ends_with($text, '`') ? ' ' : '';

        return $ticks . $pad . $text . $pad . $ticks;
    }

    /**
     * The longest run of backticks in a text, in one pass without copying any of it (audit ZKU-v-2: matching every run
     * as a string cost about 25 bytes per byte of text).
     */
    private function longestBacktickRun(string $text): int
    {
        $longest = 0;
        for ($offset = 0; ($position = strpos($text, '`', $offset)) !== false; $offset = $position + $run) {
            $run     = strspn($text, '`', $position);
            $longest = max($longest, $run);
        }

        return $longest;
    }

    /** Text with every Markdown and HTML metacharacter escaped, on one line. */
    private function escape(string $text): string
    {
        $text = str_replace(["\r\n", "\n", "\r"], ' ', $text);

        return (string) preg_replace('/([\\\\`*_\[\]<>|~&{}#!])/', '\\\\$1', $text);
    }

    /**
     * The text of a node and everything under it, without recursion (any depth).
     *
     * @param array<mixed> $node
     */
    private function plainText(array $node, string $separator = ' '): string
    {
        $parts = [];
        $stack = [$node];
        while ($stack !== []) {
            $current = array_pop($stack);
            if ($this->type($current) === 'text') {
                $parts[] = $this->text($current);
            }
            foreach (array_reverse($this->children($current)) as $child) {
                $stack[] = $child;
            }
        }

        return implode($separator, $parts);
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<array<mixed>>
     */
    private function children(array $node): array
    {
        $content = $node['content'] ?? null;
        if (!is_array($content) || !array_is_list($content)) {
            return [];
        }

        return array_values(array_filter($content, is_array(...)));
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<array<mixed>>
     */
    private function marks(array $node): array
    {
        $marks = $node['marks'] ?? null;
        if (!is_array($marks) || !array_is_list($marks)) {
            return [];
        }

        return array_values(array_filter($marks, is_array(...)));
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function attrs(array $node): array
    {
        $attrs = $node['attrs'] ?? null;

        return is_array($attrs) ? $attrs : [];
    }

    /**
     * @param array<mixed> $node
     */
    private function type(array $node): string
    {
        return $this->string($node['type'] ?? null) ?? '';
    }

    /**
     * @param array<mixed> $node
     */
    private function text(array $node): string
    {
        return $this->string($node['text'] ?? null) ?? '';
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
