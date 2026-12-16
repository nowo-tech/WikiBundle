<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Preview;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

use function mb_substr;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function trim;

/**
 * 2.12.0: the person preview of a mention: asks the host's {@see WikiPersonCardProviderInterface} and cleans what it
 * gives before it leaves the server — text without control or format characters (bidi overrides, zero-width), cut to
 * a sane length; URLs kept only when they are `https:` or a path of this site (never `javascript:`, `data:`, `//host`).
 * Stateless.
 */
final readonly class WikiPersonCards
{
    /** The handle a mention may carry (the Milkdown dialect's: letters, digits, `_`, `.`, `-`; at most 40). */
    public const HANDLE = '/^[A-Za-z0-9_](?:[A-Za-z0-9_.-]{0,38}[A-Za-z0-9_])?$/';

    /** Longest name and subtitle kept, in characters. */
    public const MAX_TEXT = 120;

    /** Longest URL kept, in bytes. */
    public const MAX_URL = 2048;

    public function __construct(private WikiPersonCardProviderInterface $provider = new NullWikiPersonCardProvider())
    {
    }

    /**
     * Whether a host provider answers person cards (audit ZLF-I-4: with the null provider no mention is marked for a
     * preview, so none asks the server for a card that can never come).
     */
    public function enabled(): bool
    {
        return !$this->provider instanceof NullWikiPersonCardProvider;
    }

    /**
     * The cleaned card of the handle for the viewer, or null (an invalid handle, an unknown person, a person the
     * viewer may not see, or a card without a name).
     *
     * @return array{name: string, subtitle: string|null, avatar_url: string|null, url: string|null}|null
     */
    public function card(WikiUserRef $viewer, string $handle, WikiSpaceSnapshot $space): ?array
    {
        if (preg_match(self::HANDLE, $handle) !== 1) {
            return null;
        }
        $card = $this->provider->card($viewer, $handle, $space);
        if (!$card instanceof WikiPersonCard) {
            return null;
        }

        return self::clean($card);
    }

    /**
     * The values of a card as the browser may show them; null when nothing is left of the name.
     *
     * @return array{name: string, subtitle: string|null, avatar_url: string|null, url: string|null}|null
     */
    public static function clean(WikiPersonCard $card): ?array
    {
        $name = self::text($card->name);
        if ($name === '') {
            return null;
        }
        $subtitle = $card->subtitle !== null ? self::text($card->subtitle) : '';

        return [
            'name'       => $name,
            'subtitle'   => $subtitle !== '' ? $subtitle : null,
            'avatar_url' => self::url($card->avatarUrl),
            'url'        => self::url($card->url),
        ];
    }

    private static function text(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            return '';
        }

        return trim(mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', $text)), 0, self::MAX_TEXT, 'UTF-8'));
    }

    /**
     * An `https:` URL or a path of this site (`/…`, not `//…` nor `/\…`), without whitespace or control characters.
     */
    private static function url(?string $url): ?string
    {
        if ($url === null || $url === '' || isset($url[self::MAX_URL]) || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }
        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? null : $url;
        }

        return preg_match('~^https://[^/?#]+~i', $url) === 1 ? $url : null;
    }
}
