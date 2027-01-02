<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown;

use Nowo\WikiBundle\PageFile\WikiPageFileExtractor;
use Nowo\WikiBundle\Template\WikiTemplateRenderer;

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
}
