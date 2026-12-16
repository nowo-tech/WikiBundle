<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

use Nowo\WikiBundle\Markdown\WikiRenderFrame;

use function explode;
use function html_entity_decode;
use function htmlspecialchars;
use function preg_match;
use function preg_replace_callback;
use function str_contains;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * 2.12.0: marks the links of a sanitized page body that have a hover preview (Twig filter `nowo_wiki_preview_marks`,
 * applied after `nowo_wiki_safe_html`):
 *
 * - a link to a page the render resolved for the reader (`[[wiki:<uuid>]]`: the URL → id map of the render's
 *   {@see WikiRenderFrame}, so only pages the reader may read) gets `data-wiki-preview-page="<id>"`;
 * - a mention (`class="nowo-md-mention"` whose text is `@handle`) gets `data-wiki-preview-person="<handle>"`.
 *
 * Works on the sanitizer's canonical output (double-quoted, entity-encoded attributes). Nothing else is changed; the
 * endpoints check every id and handle again. Pure and stateless.
 */
final class WikiPreviewMarks
{
    /** An opening `<a>` tag of sanitized HTML. */
    private const ANCHOR = '#<a\b([^>]*)>#';

    /** A mention element whose whole text is `@handle` (the sanitizer may write the `@` as `&#64;` / `&#x40;`). */
    private const MENTION = '#<(a|span)\b([^>]*\sclass="(?:[^"]*\s)?nowo-md-mention(?:\s[^"]*)?"[^>]*)>(@|&\#64;|&\#x40;)([A-Za-z0-9_](?:[A-Za-z0-9_.-]{0,38}[A-Za-z0-9_])?)</\1>#i';

    /**
     * @param string $html sanitized HTML
     * @param array<string, string>|null $pageLinks URL => page id of the links the render resolved (null: no page marks)
     * @param bool $people whether mentions are marked (a person card provider answers)
     */
    public static function mark(string $html, ?array $pageLinks, bool $people = false): string
    {
        if ($pageLinks !== null && $pageLinks !== [] && str_contains($html, '<a')) {
            $html = preg_replace_callback(self::ANCHOR, static function (array $match) use ($pageLinks): string {
                if (preg_match('#\shref="([^"]*)"#', $match[1], $href) !== 1 || str_contains($match[1], 'data-wiki-preview-')) {
                    return $match[0];
                }
                $url = explode('#', html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 2)[0];
                $id  = $pageLinks[$url] ?? null;

                return $id === null ? $match[0] : '<a' . $match[1] . ' data-wiki-preview-page="' . htmlspecialchars($id, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">';
            }, $html) ?? $html;
        }
        if ($people && str_contains($html, 'nowo-md-mention')) {
            $html = preg_replace_callback(
                self::MENTION,
                static fn (array $match): string => '<' . $match[1] . $match[2] . ' data-wiki-preview-person="' . $match[4] . '">' . $match[3] . $match[4] . '</' . $match[1] . '>',
                $html,
            ) ?? $html;
        }

        return $html;
    }
}
