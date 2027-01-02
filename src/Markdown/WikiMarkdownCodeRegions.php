<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown;

use Nowo\WikiBundle\PageFile\WikiPageFileExtractor;
use Nowo\WikiBundle\Template\WikiTemplateRenderer;

use function preg_last_error;
use function preg_match_all;

use const PREG_NO_ERROR;
use const PREG_OFFSET_CAPTURE;

/**
 * 2.19: the one definition of "code" in a Markdown body that the page files ({@see WikiPageFileExtractor},
 * which strips these regions) and the template placeholders ({@see WikiTemplateRenderer}, which
 * keeps them and fills only the text between them) share. Indented code is any line that starts with four spaces or a
 * tab: stricter than CommonMark (a list continuation indented four spaces counts as code too).
 *
 * @internal
 */
final class WikiMarkdownCodeRegions
{
    /** Fenced code, indented code and code spans (as {@see WikiMarkdownReferenceExtractor}). */
    public const CODE = [
        '/^( {0,3})(`{3,}|~{3,})[^\n]*\n.*?(?:^ {0,3}\2[`~]*[ \t]*$|\z)/ms',
        '/^(?: {4}|\t)[^\n]*$/m',
        '/(`+)(?!`).+?(?<!`)\1(?!`)/s',
    ];

    /** HTML comments (skipped like code). */
    public const COMMENT = '/<!--.*?-->/s';

    /** Every pattern, in the order they are applied: fenced code first, then indented code, code spans, comments. */
    public const ALL = [...self::CODE, self::COMMENT];

    /**
     * The matches of one pattern with their offsets, or null when PCRE failed (a backtrack, recursion or JIT stack
     * limit; audit ZWC I-2): the caller then fails closed and leaves the whole text as code, never as open text.
     *
     * @return list<array{0: string, 1: int}>|null
     */
    public static function find(string $pattern, string $text): ?array
    {
        $matches = [];
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        /** @var list<array{0: string, 1: int}> $found */
        $found = $matches[0];

        return $found;
    }
}
