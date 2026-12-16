<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Preview;

use DateTimeImmutable;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Preview\NullWikiPersonCardProvider;
use Nowo\WikiBundle\Preview\WikiPagePreview;
use Nowo\WikiBundle\Preview\WikiPersonCard;
use Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface;
use Nowo\WikiBundle\Preview\WikiPersonCards;
use Nowo\WikiBundle\Preview\WikiPreviewMarks;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.12.0: the preview value objects, the person card cleaning and the marks of the page body.
 */
final class WikiPreviewValuesTest extends TestCase
{
    public function testThePagePreviewAsJson(): void
    {
        $preview = new WikiPagePreview('id', 'Title', 'Space', 'Text', new DateTimeImmutable('2026-12-01T10:00:00+00:00'));

        self::assertSame(['id' => 'id', 'title' => 'Title', 'space' => 'Space', 'excerpt' => 'Text', 'updated_at' => '2026-12-01T10:00:00+00:00'], $preview->toArray());
    }

    public function testTheNullProviderKnowsNobody(): void
    {
        self::assertNull((new WikiPersonCards())->card($this->viewer(), 'ada', $this->space()));
        self::assertNull((new NullWikiPersonCardProvider())->card($this->viewer(), 'ada', $this->space()));
    }

    public function testAnInvalidHandleNeverReachesTheProvider(): void
    {
        $provider = $this->createMock(WikiPersonCardProviderInterface::class);
        $provider->expects(self::never())->method('card');
        $cards = new WikiPersonCards($provider);

        foreach (['', 'a b', '-ada', 'ada.', str_repeat('a', 41), '<x>'] as $handle) {
            self::assertNull($cards->card($this->viewer(), $handle, $this->space()), $handle);
        }
    }

    public function testCardsAreCleaned(): void
    {
        self::assertNull(WikiPersonCards::clean(new WikiPersonCard("\u{200B}")));
        self::assertNull(WikiPersonCards::clean(new WikiPersonCard("\xff")));
        self::assertSame(['name' => 'Ada', 'subtitle' => null, 'avatar_url' => null, 'url' => null], WikiPersonCards::clean(new WikiPersonCard('Ada', "\u{202E}")));
        self::assertSame(120, mb_strlen(WikiPersonCards::clean(new WikiPersonCard(str_repeat('é', 200)))['name'] ?? ''));

        $urls = [
            'https://cdn.example/a.png'        => 'https://cdn.example/a.png',
            '/people/ada'                      => '/people/ada',
            'http://cdn.example/a.png'         => null,
            '//evil.example'                   => null,
            '/\\evil'                          => null,
            'https:// x'                       => null,
            "https://a\x01"                    => null,
            'javascript:alert(1)'              => null,
            ''                                 => null,
            'https://' . str_repeat('a', 2050) => null,
        ];
        foreach ($urls as $url => $expected) {
            self::assertSame($expected, WikiPersonCards::clean(new WikiPersonCard('A', null, (string) $url, (string) $url))['url'] ?? null, (string) $url);
        }
        self::assertSame(['name' => 'A', 'subtitle' => 'S', 'avatar_url' => null, 'url' => null], WikiPersonCards::clean(new WikiPersonCard('A', 'S')));
    }

    public function testAKnownPersonIsCleaned(): void
    {
        $cards = new WikiPersonCards(new class implements WikiPersonCardProviderInterface {
            public function card(WikiUserRef $viewer, string $handle, WikiSpaceSnapshot $space): WikiPersonCard
            {
                return new WikiPersonCard(' Ada ', ' Eng ', null, '/p/ada');
            }
        });

        self::assertSame(['name' => 'Ada', 'subtitle' => 'Eng', 'avatar_url' => null, 'url' => '/p/ada'], $cards->card($this->viewer(), 'ada.l', $this->space()));
    }

    public function testMarksPageLinksAndMentions(): void
    {
        $html = '<p><a href="/wiki/eng/guide#set-up">Guide</a> <a href="/wiki/eng/other">Other</a> <a name="x">x</a>'
            . ' <a href="/wiki/eng/guide" data-wiki-preview-page="old">Again</a> <a href="/wiki/a&amp;b">Amp</a></p>'
            . '<p><span class="nowo-md-mention" title="Ada">@ada</span> <a class="x nowo-md-mention" href="/u">@bob.s</a>'
            . ' <span class="nowo-md-mention">@ada and more</span> <span class="nowo-md-mentions">@ada</span>'
            . ' <span class="nowo-md-mention" title="Cy">&#64;cy</span> <span class="nowo-md-mention">&#x40;dee</span></p>';
        $links = ['/wiki/eng/guide' => 'id-1', '/wiki/a&b' => 'id"2'];

        $marked = WikiPreviewMarks::mark($html, $links, true);

        self::assertStringContainsString('<a href="/wiki/eng/guide#set-up" data-wiki-preview-page="id-1">Guide</a>', $marked);
        self::assertStringContainsString('<a href="/wiki/eng/other">Other</a>', $marked);
        self::assertStringContainsString('<a name="x">x</a>', $marked);
        self::assertStringContainsString('data-wiki-preview-page="old">Again', $marked);
        self::assertStringContainsString('data-wiki-preview-page="id&quot;2"', $marked);
        self::assertStringContainsString('<span class="nowo-md-mention" title="Ada" data-wiki-preview-person="ada">@ada</span>', $marked);
        self::assertStringContainsString('<a class="x nowo-md-mention" href="/u" data-wiki-preview-person="bob.s">@bob.s</a>', $marked);
        self::assertStringContainsString('<span class="nowo-md-mention">@ada and more</span>', $marked);
        self::assertStringContainsString('<span class="nowo-md-mentions">@ada</span>', $marked);
        // The sanitized body writes the @ as an entity: kept as written.
        self::assertStringContainsString('<span class="nowo-md-mention" title="Cy" data-wiki-preview-person="cy">&#64;cy</span>', $marked);
        self::assertStringContainsString('<span class="nowo-md-mention" data-wiki-preview-person="dee">&#x40;dee</span>', $marked);

        self::assertSame($html, WikiPreviewMarks::mark($html, null));
        self::assertSame($html, WikiPreviewMarks::mark($html, []));
        self::assertSame('<p>plain</p>', WikiPreviewMarks::mark('<p>plain</p>', $links, true));
    }

    private function viewer(): WikiUserRef
    {
        return WikiUserRefs::fromUser(new TestUser());
    }

    private function space(): WikiSpaceSnapshot
    {
        return WikiSnapshots::space(new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't'));
    }
}
