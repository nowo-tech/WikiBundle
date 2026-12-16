<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Markdown;

use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\WikiBundle\Attachment\WikiAttachmentReferenceFilter;
use Nowo\WikiBundle\Embed\WikiEmbedResolver;
use Nowo\WikiBundle\Embed\WikiMilkdownEmbedProviderRegistry;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\Milkdown\WikiFilePreviewFrames;
use Nowo\WikiBundle\Markdown\WikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Markdown\WikiRenderFrame;
use Nowo\WikiBundle\Markdown\WikiRevisionBodyRenderer;
use Nowo\WikiBundle\Markdown\WikiViewerMarkdownRendererInterface;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\InMemoryAttachmentRepository;
use Nowo\WikiBundle\Tests\Unit\Embed\WikiEmbedsTest;
use Nowo\WikiBundle\Twig\WikiHtmlTwigExtension;
use PHPUnit\Framework\TestCase;

final class WikiRevisionBodyRendererTest extends TestCase
{
    private WikiPage $page;

    protected function setUp(): void
    {
        $this->page = new WikiPage(new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1'), 'p', 'P');
    }

    public function testStoredHtmlWithANeutralRendererOrAnHtmlRevision(): void
    {
        $body = new WikiRevisionBodyRenderer(new WikiMarkdownRenderer(), new WikiHtmlSanitizer());

        self::assertSame('<p>cached</p>', $body->body(new WikiPageRevision($this->page, 1, '<p>cached</p>', new TestUser(), '*source*')));
        self::assertFalse($body->hasRichContent());

        $viewer = new WikiRevisionBodyRenderer($this->viewerRenderer(), new WikiHtmlSanitizer());
        self::assertSame('<p>html</p>', $viewer->body(new WikiPageRevision($this->page, 1, '<p>html</p>', new TestUser())));
        self::assertTrue($viewer->hasRichContent());
    }

    public function testMarkdownIsRenderedForTheViewerThenSanitizedAndFiltered(): void
    {
        $revision = new WikiPageRevision($this->page, 1, '<p>cached</p>', new TestUser(), 'source');

        $plain = new WikiRevisionBodyRenderer($this->viewerRenderer(), new WikiHtmlSanitizer());
        self::assertSame('<p>viewer: source</p><a href="/wiki/attachments/0b6f4f0e-3c55-4d0a-9a43-1f7a2c9e8d10">f</a>', $plain->body($revision));

        $filtered = new WikiRevisionBodyRenderer($this->viewerRenderer(), new WikiHtmlSanitizer(), new WikiAttachmentReferenceFilter(new InMemoryAttachmentRepository()));
        self::assertStringNotContainsString('0b6f4f0e', $filtered->body($revision));
        self::assertStringContainsString('<p>viewer: source</p>', $filtered->body($revision));
    }

    public function testTheRenderRunsInAFrameNamingItsSpaceAndPage(): void
    {
        $context  = new WikiRenderContext();
        $seen     = [];
        $renderer = new class($context, $seen) implements WikiMarkdownRendererInterface, WikiViewerMarkdownRendererInterface {
            /** @param list<WikiRenderFrame|null> $seen */
            public function __construct(private readonly WikiRenderContext $context, private array &$seen)
            {
            }

            public function render(string $markdown): string
            {
                return 'neutral';
            }

            public function renderForViewer(string $markdown): string
            {
                $this->seen[] = $this->context->current();

                return '<p>' . $markdown . '</p>';
            }
        };

        $body = new WikiRevisionBodyRenderer($renderer, new WikiHtmlSanitizer(), null, $context);

        self::assertSame('<p>source</p>', $body->body(new WikiPageRevision($this->page, 1, '<p>cached</p>', new TestUser(), 'source')));
        self::assertCount(1, $seen);
        self::assertInstanceOf(WikiRenderFrame::class, $seen[0]);
        self::assertSame($this->page, $seen[0]->page);
        self::assertSame($this->page->getSpace(), $seen[0]->space);
        self::assertNull($context->current());
    }

    /** 2.12.0: the page links the render resolved (URL => id), for the hover preview marks. */
    public function testBodyWithLinksReturnsTheResolvedPageLinks(): void
    {
        $context  = new WikiRenderContext();
        $renderer = new class($context) implements WikiMarkdownRendererInterface, WikiViewerMarkdownRendererInterface {
            public function __construct(private readonly WikiRenderContext $context)
            {
            }

            public function render(string $markdown): string
            {
                return 'neutral';
            }

            public function renderForViewer(string $markdown): string
            {
                $this->context->current()?->recordPageLink('/wiki/eng/guide', 'id-1');

                return '<p><a href="/wiki/eng/guide">' . $markdown . '</a></p>';
            }
        };
        $revision = new WikiPageRevision($this->page, 1, '<p>cached</p>', new TestUser(), 'guide');

        $body = (new WikiRevisionBodyRenderer($renderer, new WikiHtmlSanitizer(), null, $context))->bodyWithLinks($revision);
        self::assertSame(['/wiki/eng/guide' => 'id-1'], $body['links']);
        self::assertStringContainsString('href="/wiki/eng/guide"', $body['html']);

        self::assertSame([], (new WikiRevisionBodyRenderer($renderer, new WikiHtmlSanitizer()))->bodyWithLinks($revision)['links']);
        self::assertSame(['html' => '<p>cached</p>', 'links' => []], (new WikiRevisionBodyRenderer(new WikiMarkdownRenderer(), new WikiHtmlSanitizer()))->bodyWithLinks($revision));
    }

    private function viewerRenderer(): WikiMarkdownRendererInterface
    {
        return new class implements WikiMarkdownRendererInterface, WikiViewerMarkdownRendererInterface {
            public function render(string $markdown): string
            {
                return 'neutral';
            }

            public function renderForViewer(string $markdown): string
            {
                return '<p onclick="x()">viewer: ' . $markdown . '</p><a href="/wiki/attachments/0b6f4f0e-3c55-4d0a-9a43-1f7a2c9e8d10">f</a><script>x</script>';
            }
        };
    }

    /** 2.13.0: the page view's body is the one render that asks for embed frames (with and without a render frame). */
    public function testThePageViewAsksForEmbedFrames(): void
    {
        $frames   = new WikiFilePreviewFrames();
        $renderer = new MilkdownWikiMarkdownRenderer([], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver(), embeds: new WikiEmbedResolver(new WikiMilkdownEmbedProviderRegistry(WikiEmbedsTest::profiles())), embedFrames: $frames);
        $revision = new WikiPageRevision($this->page, 1, '<p>cached</p>', new TestUser(), '::embed{provider=youtube id=dQw4w9WgXcQ}');
        $twig     = new WikiHtmlTwigExtension(new WikiHtmlSanitizer(), previewFrames: $frames);

        foreach ([null, new WikiRenderContext()] as $context) {
            $html = $twig->sanitize((new WikiRevisionBodyRenderer($renderer, new WikiHtmlSanitizer(), null, $context, $frames))->body($revision));
            self::assertStringContainsString('<iframe class="nowo-wiki-embed__frame" src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"', $html);
        }
        // Without the frames service the embed is a link card.
        self::assertStringContainsString('nowo-wiki-embed__link', (new WikiRevisionBodyRenderer($renderer, new WikiHtmlSanitizer()))->body($revision));
    }
}
