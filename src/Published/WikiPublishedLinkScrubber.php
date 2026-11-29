<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\WikiBundle;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function is_string;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function rawurldecode;
use function rtrim;
use function str_contains;
use function strip_tags;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PREG_OFFSET_CAPTURE;

/**
 * 2.3 (audits ZEM-M1, ZEM-v-M1): **deny by default** for references into the private wiki in what anonymous readers
 * get — the public body and the search's matching and excerpts.
 *
 * Every occurrence of a private mount ({@see WikiPrivatePathPatterns}: the paths of the bundle's private and API routes,
 * from the router, never from a request) in the **decoded** text — absolute on any host, host-only, `www.`,
 * protocol-relative, root-relative, with a trailing slash, query or fragment, percent-encoded or in another letter case —
 * is replaced: by the public URL when the whole reference resolves (through one of the private routes, `_route`, a
 * trailing slash ignored) to a public page or space of the same owner, else by *Content not visible* (HTML) or nothing
 * (plain text). In HTML, text nodes and attributes are decoded, scrubbed and escaped again; a link into the private wiki
 * keeps its label only when the label shows neither its path nor a mount (else the label is replaced too); any other
 * attribute that holds a mount is dropped (an image with it goes).
 *
 * Lookups are batched and memoised per call: one query for the owner's public spaces, one for the pages referenced.
 * Stateless (worker mode): nothing is kept between calls.
 *
 * @internal
 */
final readonly class WikiPublishedLinkScrubber
{
    /** An anchor of sanitized HTML: attributes and inner HTML. */
    private const ANCHOR = '#<a\b([^>]*)>(.*?)</a>#s';

    /** A start tag with attributes. */
    private const TAG = '#<([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>#';

    /** A double-quoted attribute (the sanitizer's canonical form). */
    private const ATTRIBUTE = '#\s([a-zA-Z_:][-a-zA-Z0-9_:.]*)="([^"]*)"#';

    /** A text node (what follows a tag end or the start, up to the next tag). */
    private const TEXT_NODE = '#(^|>)([^<]+)#';

    /** Trailing punctuation that ends a sentence rather than a reference. */
    private const TRAILING = '.,;:!?)]}\'"';

    public function __construct(
        private WikiPublishedPages $pages,
        private WikiPublishedUrls $urls,
        private WikiPrivatePathPatterns $patterns,
        private ?UrlMatcherInterface $matcher = null,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /** The sanitized HTML of a public page of the space, scrubbed. */
    public function scrubHtml(WikiSpace $space, string $html): string
    {
        $regex = $this->regex();
        if (!self::matches($regex, self::decode($html))) {
            return $html;
        }
        $map    = $this->resolve(WikiPublishedUrls::scopeOf($space), [self::decode($html)], $regex);
        $hidden = htmlspecialchars($this->hiddenLabel(), ENT_QUOTES | ENT_HTML5);

        $html = self::replace(self::ANCHOR, static function (array $match) use ($regex, $map, $hidden): string {
            $found     = [];
            $href      = self::matches('#\shref="([^"]*)"#', $match[1], $found) ? self::decode($found[1]) : '';
            $reference = [];
            if ($href === '' || !self::matches($regex, $href, $reference)) {
                return $match[0];
            }
            $url   = $map[self::key($reference['path'])] ?? null;
            $label = self::decode(strip_tags($match[2]));
            $leaks = self::matches($regex, $label) || str_contains(strtolower($label), strtolower(rtrim(self::stripTail($reference['path']), '/')));
            if ($url === null) {
                return $leaks ? $hidden : $match[2];
            }

            return '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_HTML5) . '">' . ($leaks ? htmlspecialchars($url, ENT_QUOTES | ENT_HTML5) : $match[2]) . '</a>';
        }, $html);

        // Any other attribute holding a mount goes; an image that loses its source goes entirely.
        $html = self::replace(self::TAG, static function (array $tag) use ($regex): string {
            $dropped = [];
            $attrs   = self::replace(self::ATTRIBUTE, static function (array $attr) use ($regex, &$dropped): string {
                if (self::matches($regex, self::decode($attr[2]))) {
                    $dropped[] = strtolower($attr[1]);

                    return '';
                }

                return $attr[0];
            }, $tag[2]);
            if ($dropped === []) {
                return $tag[0];
            }

            return strtolower($tag[1]) === 'img' ? '' : '<' . $tag[1] . $attrs . '>';
        }, $html);

        return self::replace(self::TEXT_NODE, static function (array $node) use ($regex, $map, $hidden): string {
            $text = self::decode($node[2]);
            if (!self::matches($regex, $text)) {
                return $node[0];
            }
            $parts = [];
            $last  = 0;
            /** @var array{0: list<array{0: string, 1: int}>, path: list<array{0: string, 1: int}>} $matches */
            $matches = self::all($regex, $text, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as $index => [$whole, $offset]) {
                $kept    = rtrim($whole, self::TRAILING);
                $parts[] = htmlspecialchars(substr($text, $last, $offset - $last), ENT_QUOTES | ENT_HTML5);
                $url     = $map[self::key($matches['path'][$index][0])] ?? null;
                $parts[] = $url === null ? $hidden : htmlspecialchars($url, ENT_QUOTES | ENT_HTML5);
                $last    = $offset + strlen($kept);
            }
            $parts[] = htmlspecialchars(substr($text, $last), ENT_QUOTES | ENT_HTML5);

            return $node[1] . implode('', $parts);
        }, $html);
    }

    /**
     * Plain texts of the owner's pages (a revision's `content_text`), scrubbed: a reference to a public page becomes its
     * public URL, any other one disappears. One batch for all texts.
     *
     * @param array<array-key, string> $texts
     *
     * @return array<array-key, string> the same keys
     */
    public function scrubTexts(WikiPublishedScope $scope, array $texts): array
    {
        $regex = $this->regex();
        $map   = $this->resolve($scope, $texts, $regex);

        return array_map(static fn (string $text): string => self::replace($regex, static function (array $match) use ($map): string {
            $kept = rtrim($match[0], self::TRAILING);

            return ($map[self::key($match['path'])] ?? '') . substr($match[0], strlen($kept));
        }, $text), $texts);
    }

    /**
     * Every reference of the texts → the public URL of its page or space, or null (hidden). Router matches memoised per
     * reference; one query for the owner's public spaces, one for the pages.
     *
     * @param array<array-key, string> $texts
     *
     * @return array<string, string|null> normalised reference => public URL or null
     */
    private function resolve(WikiPublishedScope $scope, array $texts, string $regex): array
    {
        /** @var array<string, array{0: string|null, 1: string|null}|null> $targets */
        $targets = [];
        foreach ($texts as $text) {
            /** @var array{path: list<string>} $matches */
            $matches = self::all($regex, $text);
            foreach ($matches['path'] as $path) {
                $key = self::key($path);
                if (!array_key_exists($key, $targets)) {
                    $targets[$key] = $this->target($key);
                }
            }
        }

        $map    = [];
        $spaces = [];
        $wanted = [];
        foreach ($targets as $target) {
            if ($target !== null && $target[0] !== null) {
                $wanted[$target[0]][$target[1] ?? ''] = true;
            }
        }
        if ($wanted !== []) {
            foreach ($this->pages->spaces($scope) as $space) {
                if (isset($wanted[$space->getSlug()])) {
                    $spaces[$space->getSlug()] = $space;
                }
            }
        }
        $pages = [];
        if ($spaces !== []) {
            $slugs = [];
            foreach ($wanted as $spaceSlug => $pageSlugs) {
                foreach (array_keys($pageSlugs) as $pageSlug) {
                    if (isset($spaces[$spaceSlug]) && $pageSlug !== '') {
                        $slugs[(string) $pageSlug] = true;
                    }
                }
            }
            foreach ($this->pages->pagesBySlugs(array_values($spaces), array_map(strval(...), array_keys($slugs))) as $page) {
                $pages[$page->getSpace()->getSlug() . "\0" . $page->getSlug()] = $page;
            }
        }
        foreach ($targets as $key => $target) {
            $map[$key] = null;
            if ($target === null || $target[0] === null || !isset($spaces[$target[0]])) {
                continue;
            }
            if ($target[1] === null) {
                $map[$key] = $this->urls->spaceUrl($spaces[$target[0]]);
                continue;
            }
            $page      = $pages[$target[0] . "\0" . $target[1]] ?? null;
            $map[$key] = $page instanceof WikiPage ? $this->urls->pageUrl($page) : null;
        }

        return $map;
    }

    /**
     * The [space slug, page slug] of a normalised reference matched by one of the private routes (`_route`), or null.
     *
     * @return array{0: string|null, 1: string|null}|null
     */
    private function target(string $path): ?array
    {
        if (!$this->matcher instanceof UrlMatcherInterface || $path === '') {
            return null;
        }
        $context = $this->matcher->getContext();
        $this->matcher->setContext((clone $context)->setHost('')->setMethod('GET')->setBaseUrl('')->setScheme('http'));
        try {
            $attributes = $this->matcher->match($path);
        } catch (RoutingException) {
            return null;
        } finally {
            $this->matcher->setContext($context);
        }
        $route = $attributes['_route'] ?? null;
        if (!is_string($route) || !isset($this->patterns->patterns()['routes'][$route])) {
            return null;
        }
        $spaceSlug = $attributes['spaceSlug'] ?? null;
        $pageSlug  = $attributes['pageSlug'] ?? null;

        return [is_string($spaceSlug) ? $spaceSlug : null, is_string($pageSlug) ? $pageSlug : null];
    }

    /** A reference path normalised for matching: no query or fragment, decoded, no trailing slash or punctuation. */
    private static function key(string $path): string
    {
        $path = self::stripTail($path);
        foreach (['?', '#'] as $end) {
            $at = strpos($path, $end);
            if ($at !== false) {
                $path = substr($path, 0, $at);
            }
        }
        $path = rawurldecode(rawurldecode($path));
        $path = preg_replace('#/{2,}#', '/', $path) ?? throw WikiPrivatePathsException::regexFailed();

        return rtrim($path, '/');
    }

    /**
     * Audit ZEM-v3-L1: a regex that fails (backtracking or JIT limit) refuses; the input is never returned unscrubbed.
     *
     * @param array<array-key, mixed> $found
     *
     * @param-out array<array-key, mixed> $found
     *
     * @throws WikiPrivatePathsException
     */
    private static function matches(string $regex, string $subject, array &$found = []): bool
    {
        $result = preg_match($regex, $subject, $found);
        if ($result === false) {
            throw WikiPrivatePathsException::regexFailed();
        }

        return $result === 1;
    }

    /**
     * @throws WikiPrivatePathsException
     *
     * @return array<array-key, mixed>
     */
    private static function all(string $regex, string $subject, int $flags = 0): array
    {
        if (preg_match_all($regex, $subject, $matches, $flags) === false) {
            throw WikiPrivatePathsException::regexFailed();
        }

        return $matches;
    }

    /**
     * @param callable(array<array-key, string>): string $callback
     *
     * @throws WikiPrivatePathsException
     */
    private static function replace(string $regex, callable $callback, string $subject): string
    {
        return preg_replace_callback($regex, $callback, $subject) ?? throw WikiPrivatePathsException::regexFailed();
    }

    private static function stripTail(string $path): string
    {
        return rtrim($path, self::TRAILING);
    }

    private static function decode(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Audit ZEM-v2-M1: fail closed — without private mounts nothing could be scrubbed, so nothing is rendered.
     *
     * @throws WikiPrivatePathsException
     */
    private function regex(): string
    {
        return $this->patterns->patterns()['regex'] ?? throw WikiPrivatePathsException::noPrivateRoutes();
    }

    private function hiddenLabel(): string
    {
        return $this->translator?->trans('wiki.published.hidden_link', [], WikiBundle::TRANSLATION_DOMAIN) ?? 'Content not visible';
    }
}
