<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use Nowo\WikiBundle\Markdown\WikiMarkdownCodeRegions;
use Nowo\WikiBundle\Ui\WikiDateFormatterInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function implode;
use function max;
use function mb_substr;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function strlen;
use function substr;
use function trim;

/**
 * 2.19 (WK-TEMPLATES): fills the `{{placeholders}}` of a template, once. One pass of {@see self::PLACEHOLDER} over the
 * title and over the open parts of the body: a value is never scanned again (no recursion, no Twig, no `eval`, no
 * expression language) and an unknown name stays as it is written.
 *
 * - Order: the built-ins (`date`, `time`, `datetime`, `author`, `space`, and in the body `title`), then the caller's
 *   variables, then the host resolver. A built-in name cannot be shadowed. `{{title}}` in the template's title stays
 *   as written (no self-reference).
 * - Body values are cut to {@see self::MAX_VALUE} characters, lose control characters and line breaks, and are
 *   escaped as Markdown inline text (audit ZVX L3): `<`, `>` and `&` become `&lt;` `&gt;` `&amp;`, every other
 *   CommonMark ASCII punctuation character gets a backslash. Title values are plain text (trimmed, one line); the title
 *   is cut to {@see WikiTemplateInput::MAX_TITLE}.
 * - Code is left alone (Q-T3): fenced and indented code blocks, code spans and HTML comments, found with the patterns
 *   the page files use ({@see WikiMarkdownCodeRegions}): the body is split into text and code parts, only the text is
 *   filled and the parts are joined back byte for byte (audit ZVX-v Info 1). Indented code is any line that starts with
 *   four spaces or a tab (stricter than CommonMark: a list continuation indented four spaces stays as written too).
 * - At most `templates.max_placeholders` occurrences are filled (title first, then the body); the rest stay as written.
 *   Each distinct name is resolved once per call (a local memo, never a property).
 * - A resolver that throws leaves that placeholder as written (every occurrence of this call) and logs one warning
 *   with the name only (REQ-OBS-001).
 *
 * Stateless (FrankenPHP worker mode).
 *
 * @internal
 */
final readonly class WikiTemplateRenderer
{
    /** A placeholder: `{{ name }}` or `{{ a.b }}`, lowercase. */
    public const PLACEHOLDER = '/\{\{\s*([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*)\s*\}\}/';

    /** Longest placeholder name. */
    public const MAX_NAME = 64;

    /** Longest value in the body, in characters. */
    public const MAX_VALUE = 1000;

    /** Default of `templates.max_placeholders`. */
    public const DEFAULT_MAX_PLACEHOLDERS = 100;

    /** The built-in names, in no particular order. */
    public const BUILT_INS = ['date', 'time', 'datetime', 'author', 'space', 'title'];

    /** CommonMark's ASCII punctuation, minus the three written as entities. */
    private const BACKSLASHED = '!"#$%\'()*+,-./:;=?@[\\]^_`{|}~';

    public function __construct(
        private int $maxPlaceholders = self::DEFAULT_MAX_PLACEHOLDERS,
        private ?WikiDateFormatterInterface $dateFormatter = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Renders a template.
     *
     * @param string $title the template's title
     * @param string $body the template's Markdown body
     * @param string|null $pageTitle the new page's title given by the caller (null: the rendered template title); it is
     *                               plain text and is never scanned
     * @param WikiTemplatePlaceholderResolverInterface|null $resolver the host resolver (`templates.placeholder_resolver`)
     *
     * @return array{title: string, body: string}
     */
    public function render(string $title, string $body, ?string $pageTitle, WikiTemplateContext $ctx, ?WikiTemplatePlaceholderResolverInterface $resolver = null): array
    {
        // The memo of this call only (worker mode: never a property). name => value, or null for "leave as written".
        $memo   = [];
        $budget = max(0, $this->maxPlaceholders);
        if ($pageTitle === null) {
            $titleText = self::plain(preg_replace_callback(self::PLACEHOLDER, function (array $match) use (&$memo, &$budget, $ctx, $resolver): string {
                if ($match[1] === 'title') {
                    // No self-reference: {{title}} in the title stays literal (it does not use the budget).
                    return $match[0];
                }

                return $this->fill($match, $memo, $budget, $ctx, $resolver, '', false) ?? $match[0];
            }, $title) ?? $title);
        } else {
            $titleText = self::plain($pageTitle);
        }
        $titleText = trim(mb_substr($titleText, 0, WikiTemplateInput::MAX_TITLE));

        $parts = [];
        foreach (self::segments($body) as [$code, $text]) {
            // A closure with references, not an arrow function: the memo and the budget carry over between matches.
            $parts[] = $code ? $text : (preg_replace_callback(self::PLACEHOLDER, function (array $match) use (&$memo, &$budget, $ctx, $resolver, $titleText): string {
                return $this->fill($match, $memo, $budget, $ctx, $resolver, $titleText, true) ?? $match[0];
            }, $text) ?? $text);
        }

        return ['title' => $titleText, 'body' => implode('', $parts)];
    }

    /**
     * The placeholders the renderer would fill in the title and the open parts of the body (code left out), capped at
     * nothing: what `templates.max_placeholders` is compared with when a template is written.
     */
    public function count(string $title, string $body): int
    {
        $count = preg_match_all(self::PLACEHOLDER, $title);
        foreach (self::segments($body) as [$code, $text]) {
            if (!$code) {
                $count += (int) preg_match_all(self::PLACEHOLDER, $text);
            }
        }

        return (int) $count;
    }

    /**
     * The body cut into open text and code (fenced / indented code, code spans, HTML comments), in order; the parts
     * joined give the body back unchanged.
     *
     * @return list<array{0: bool, 1: string}> [is code, text]
     */
    public static function segments(string $markdown): array
    {
        $segments = [[false, $markdown]];
        foreach (WikiMarkdownCodeRegions::ALL as $pattern) {
            $next = [];
            foreach ($segments as [$code, $text]) {
                if ($code || $text === '') {
                    $next[] = [$code, $text];

                    continue;
                }
                $found = WikiMarkdownCodeRegions::find($pattern, $text);
                if ($found === null) {
                    // Audit ZWC I-2: PCRE failed; fail closed, the whole body stays as written (nothing is filled).
                    return [[true, $markdown]];
                }
                if ($found === []) {
                    $next[] = [false, $text];

                    continue;
                }
                $offset = 0;
                foreach ($found as [$match, $start]) {
                    if ($start > $offset) {
                        $next[] = [false, substr($text, $offset, $start - $offset)];
                    }
                    $next[] = [true, $match];
                    $offset = $start + strlen($match);
                }
                if ($offset < strlen($text)) {
                    $next[] = [false, substr($text, $offset)];
                }
            }
            $segments = self::merge($next);
        }

        return $segments;
    }

    /**
     * Joins neighbouring parts of the same kind.
     *
     * @param list<array{0: bool, 1: string}> $segments
     *
     * @return list<array{0: bool, 1: string}>
     */
    private static function merge(array $segments): array
    {
        $out  = [];
        $kind = null;
        $buf  = '';
        foreach ($segments as [$code, $text]) {
            if ($kind !== null && $kind !== $code) {
                $out[] = [$kind, $buf];
                $buf   = '';
            }
            $kind = $code;
            $buf .= $text;
        }
        if ($kind !== null) {
            $out[] = [$kind, $buf];
        }

        return $out;
    }

    /**
     * The text of one occurrence, or null to leave it as written.
     *
     * @param array<int, string> $match
     * @param array<string, string|null> $memo
     */
    private function fill(array $match, array &$memo, int &$budget, WikiTemplateContext $ctx, ?WikiTemplatePlaceholderResolverInterface $resolver, string $title, bool $body): ?string
    {
        $name = $match[1];
        if (strlen($name) > self::MAX_NAME || $budget <= 0) {
            return null;
        }
        --$budget;
        $key = ($body ? 'b:' : 't:') . $name;
        if (!array_key_exists($key, $memo)) {
            $memo[$key] = $this->value($name, $ctx, $resolver, $title, $body, $memo);
        }
        $value = $memo[$key];
        if ($value === null) {
            return null;
        }

        return $body ? self::markdown($value) : self::plain($value);
    }

    /**
     * The raw value of a name: a built-in, else the caller's variable, else the resolver's answer (null: unknown, or the
     * resolver failed).
     *
     * @param array<string, string|null> $memo
     */
    private function value(string $name, WikiTemplateContext $ctx, ?WikiTemplatePlaceholderResolverInterface $resolver, string $title, bool $body, array $memo): ?string
    {
        $builtIn = match ($name) {
            'date'     => $this->dateFormatter?->format($ctx->now, WikiDateFormatterInterface::KIND_DATE) ?? $ctx->now->format('Y-m-d'),
            'time'     => $ctx->now->format('H:i'),
            'datetime' => $this->dateFormatter?->format($ctx->now, WikiDateFormatterInterface::KIND_DATETIME) ?? $ctx->now->format('Y-m-d H:i'),
            'author'   => $ctx->actorLabel,
            'space'    => $ctx->spaceName,
            'title'    => $body ? $title : null,
            default    => false,
        };
        if ($builtIn !== false) {
            return $builtIn;
        }
        if (array_key_exists($name, $ctx->variables)) {
            return $ctx->variables[$name];
        }
        if (!$resolver instanceof WikiTemplatePlaceholderResolverInterface) {
            return null;
        }
        // The other half of the memo (title or body) already asked the resolver: the same answer.
        $other = ($body ? 't:' : 'b:') . $name;
        if (array_key_exists($other, $memo)) {
            return $memo[$other];
        }
        try {
            return $resolver->resolve($name, $ctx);
        } catch (Throwable) {
            $this->logger->warning('Wiki: a template placeholder resolver failed; the placeholder was left as written.', ['bundle' => 'nowo_wiki', 'placeholder' => $name]);

            return null;
        }
    }

    /** A title value: one trimmed line without control characters. */
    private static function plain(string $value): string
    {
        return trim((string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $value));
    }

    /** A body value: one line of at most {@see self::MAX_VALUE} characters, escaped as Markdown inline text. */
    private static function markdown(string $value): string
    {
        $value = mb_substr((string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $value), 0, self::MAX_VALUE);
        $out   = '';
        for ($i = 0, $length = strlen($value); $i < $length; ++$i) {
            $char = $value[$i];
            $out .= match (true) {
                $char === '&'                          => '&amp;',
                $char === '<'                          => '&lt;',
                $char === '>'                          => '&gt;',
                str_contains(self::BACKSLASHED, $char) => '\\' . $char,
                default                                => $char,
            };
        }

        return $out;
    }
}
