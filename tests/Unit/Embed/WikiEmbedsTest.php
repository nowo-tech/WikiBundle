<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Embed;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Node\Block\Document;
use Nowo\MilkdownEditorBundle\Embed\EmbedProvider;
use Nowo\MilkdownEditorBundle\Embed\EmbedProviderSourceInterface;
use Nowo\MilkdownEditorBundle\Markdown\Node\LeafDirective;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\MilkdownEditorBundle\ProfileRegistry;
use Nowo\WikiBundle\DependencyInjection\WikiExtension;
use Nowo\WikiBundle\Embed\WikiEmbedProviderRegistryInterface;
use Nowo\WikiBundle\Embed\WikiEmbedRenderer;
use Nowo\WikiBundle\Embed\WikiEmbedResolver;
use Nowo\WikiBundle\Embed\WikiMilkdownEmbedProviderRegistry;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\Milkdown\WikiFilePreviewFrames;
use Nowo\WikiBundle\Markdown\Milkdown\WikiLeafDirectiveRenderer;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Twig\WikiHtmlTwigExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

use function array_fill;
use function array_map;
use function implode;
use function str_repeat;
use function str_replace;
use function substr_count;

/**
 * 2.13.0 (Milkdown 1.20 `::embed`): the server render of embeds. The stored form is provider + id only; the frame URL
 * is rebuilt from the host's provider registry, the frame is sandboxed, and only the page view frames it. A refused
 * directive never becomes a frame or a link; published pages get a link, the neutral cache the provider's title.
 */
#[CoversClass(WikiEmbedRenderer::class)]
#[CoversClass(WikiEmbedResolver::class)]
#[CoversClass(WikiMilkdownEmbedProviderRegistry::class)]
#[CoversClass(WikiFilePreviewFrames::class)]
#[CoversClass(WikiLeafDirectiveRenderer::class)]
#[CoversClass(MilkdownWikiMarkdownRenderer::class)]
final class WikiEmbedsTest extends TestCase
{
    /** The demo's example provider. */
    public const YOUTUBE = [
        'name'     => 'youtube',
        'match'    => '^https://(?:www\.)?youtube\.com/watch\?v=([\w-]{11})',
        'id'       => '[\w-]{11}',
        'template' => 'https://www.youtube-nocookie.com/embed/{id}',
        'aspect'   => '16/9',
        'title'    => 'Video',
    ];

    /** A provider whose id pattern accepts dots (for the `..` case). */
    private const DOCS = [
        'name'     => 'docs',
        'match'    => '^https://docs\.example\.org/v/([\w.]{1,20})',
        'id'       => '[\w.]{1,20}',
        'template' => 'https://viewer.example.org/v/{id}?embed=1',
        'aspect'   => '4/3',
        'title'    => 'Doc "viewer" <b>',
    ];

    /** A provider on the host's own origin (refused by embeds.own_origins). */
    private const OWN = [
        'name'     => 'own',
        'match'    => '^https://wiki\.example\.com/files/([\w-]{1,40})',
        'id'       => '[\w-]{1,40}',
        'template' => 'https://wiki.example.com/files/{id}/view',
        'title'    => 'Own file',
    ];

    /** A provider on the request's origin only (the defence in depth of ZLN-M1). */
    private const SAME_HOST = [
        'name'     => 'samehost',
        'match'    => '^https://app\.example\.net/f/([\w-]{1,40})',
        'id'       => '[\w-]{1,40}',
        'template' => 'https://app.example.net/f/{id}',
        'title'    => 'Same host',
    ];

    private const VIDEO = '::embed{provider=youtube id=dQw4w9WgXcQ}';

    private const FRAME = '<iframe class="nowo-wiki-embed__frame" src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ" title="Video" sandbox="allow-scripts allow-same-origin allow-presentation" allow="fullscreen" referrerpolicy="no-referrer" loading="lazy"></iframe>';

    private WikiFilePreviewFrames $frames;

    protected function setUp(): void
    {
        $this->frames = new WikiFilePreviewFrames();
    }

    /**
     * @param list<array<string, string>> $providers
     * @param list<string> $ownOrigins
     */
    public static function profiles(array $providers = [self::YOUTUBE, self::DOCS, self::OWN, self::SAME_HOST], array $ownOrigins = ['https://wiki.example.com']): ProfileRegistry
    {
        return new ProfileRegistry(['wiki' => [
            'features'        => [],
            'theme'           => 'auto',
            'min_height'      => '12rem',
            'icon_sprite_url' => null,
            'icons'           => [],
            'upload_max_size' => 0,
            'upload_accept'   => [],
            'embeds'          => ['providers' => $providers, 'own_origins' => $ownOrigins],
        ]], 'wiki');
    }

    private function resolver(?WikiEmbedProviderRegistryInterface $registry = null, ?ProfileRegistry $profiles = null, string $requestUrl = 'https://app.example.net/tools/wiki'): WikiEmbedResolver
    {
        $profiles ??= self::profiles();
        $stack = new RequestStack();
        $stack->push(Request::create($requestUrl));

        return new WikiEmbedResolver($registry ?? new WikiMilkdownEmbedProviderRegistry($profiles), $profiles, $stack);
    }

    private function renderer(?WikiEmbedResolver $resolver = null, bool $public = true): MilkdownWikiMarkdownRenderer
    {
        return new MilkdownWikiMarkdownRenderer(
            [],
            new NullPageResolver(),
            new NullUserResolver(),
            new AllowlistIconResolver(),
            publicPages: $public ? new NullPageResolver() : null,
            embeds: $resolver ?? $this->resolver(),
            embedFrames: $this->frames,
        );
    }

    /** The page sanitizer of `editor.type: milkdown` (the dialect's attributes on top of the defaults). */
    private function sanitizer(): WikiHtmlSanitizer
    {
        return new WikiHtmlSanitizer(WikiHtmlSanitizer::DEFAULT_EMBED_HOSTS, WikiExtension::MILKDOWN_SANITIZER_ELEMENTS, WikiExtension::MILKDOWN_SANITIZER_ATTRIBUTES);
    }

    /** The page view: the per-viewer render inside withEmbedFrames(), then `nowo_wiki_safe_html`. */
    private function pageView(string $markdown, ?MilkdownWikiMarkdownRenderer $renderer = null): string
    {
        $renderer ??= $this->renderer();
        $html = $this->frames->withEmbedFrames(static fn (): string => $renderer->renderForViewer($markdown));

        return (new WikiHtmlTwigExtension($this->sanitizer(), previewFrames: $this->frames))->sanitize($this->sanitizer()->sanitize($html));
    }

    public function testAValidEmbedIsASandboxedFrameOnThePageView(): void
    {
        $raw = $this->frames->withEmbedFrames(fn (): string => $this->renderer()->renderForViewer(self::VIDEO));
        // Before the sanitizer only a placeholder: the frame is put back after it.
        self::assertStringNotContainsString('<iframe', $raw);
        self::assertSame(1, substr_count($raw, 'class="nowo-wiki-file-frame nowo-wiki-file-frame--'));

        $html = $this->pageView(self::VIDEO);
        self::assertStringContainsString(self::FRAME, $html);
        self::assertStringContainsString('class="nowo-md-directive nowo-md-directive--leaf nowo-wiki-directive nowo-wiki-embed nowo-wiki-embed--frame nowo-wiki-embed--16-9" data-directive="embed"', $html);
        self::assertStringContainsString('<div class="nowo-wiki-embed__box"><iframe', $html);
        self::assertStringNotContainsString('style=', $html);
        self::assertStringNotContainsString('nowo-wiki-file-frame', $html);
    }

    public function testTheAspectAndTitleComeFromTheProviderEscaped(): void
    {
        $html = $this->pageView('::embed{provider=docs id=a.b_c1}');

        self::assertStringContainsString('nowo-wiki-embed--4-3', $html);
        self::assertStringContainsString('src="https://viewer.example.org/v/a.b_c1?embed=1"', $html);
        self::assertStringContainsString('title="Doc &quot;viewer&quot; &lt;b&gt;"', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileEmbeds(): iterable
    {
        yield 'extra src attribute' => ['::embed{provider=youtube id=dQw4w9WgXcQ src="https://evil.example/x"}'];
        yield 'extra allow attribute' => ['::embed{provider=youtube id=dQw4w9WgXcQ allow="camera"}'];
        yield 'a url attribute' => ['::embed{provider=youtube id=dQw4w9WgXcQ url="https://evil.example/x"}'];
        yield 'a label' => ['::embed[Watch this]{provider=youtube id=dQw4w9WgXcQ}'];
        yield 'dot-dot id' => ['::embed{provider=docs id=..}'];
        yield 'dot id' => ['::embed{provider=docs id=.}'];
        yield 'id the pattern refuses' => ['::embed{provider=youtube id="dQw4w9WgXcQ/../../x"}'];
        yield 'too long id' => ['::embed{provider=docs id=' . str_repeat('a', 129) . '}'];
        yield 'unknown provider' => ['::embed{provider=vimeo id=12345}'];
        yield 'no provider' => ['::embed{id=dQw4w9WgXcQ}'];
        yield 'own-origin template' => ['::embed{provider=own id=report-1}'];
        yield 'request-origin template' => ['::embed{provider=samehost id=file-1}'];
        yield 'raw iframe in Markdown' => ['<iframe src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"></iframe>'];
        yield 'raw srcdoc iframe in Markdown' => ['<iframe srcdoc="<script>alert(1)</script>"></iframe>'];
    }

    #[DataProvider('hostileEmbeds')]
    public function testHostileEmbedsNeverFrame(string $markdown): void
    {
        $html = $this->pageView($markdown);

        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringNotContainsString('href="https://wiki.example.com', $html);
        self::assertStringNotContainsString('href="https://app.example.net', $html);
        // A refused directive is never a link either.
        self::assertStringNotContainsString('nowo-wiki-embed__link', $html);
        self::assertStringNotContainsString('nowo-wiki-embed--frame', $html);
    }

    public function testARefusedDirectiveReadsAsItsLabelOrProvider(): void
    {
        $html = $this->pageView('::embed[Watch <this>]{provider=youtube id=dQw4w9WgXcQ}');
        self::assertStringContainsString('class="nowo-md-directive nowo-md-directive--leaf nowo-wiki-directive nowo-wiki-embed nowo-wiki-embed--invalid" data-directive="embed"><span class="nowo-wiki-directive__text">Watch &lt;this&gt;</span>', $html);

        self::assertStringContainsString('<span class="nowo-wiki-directive__text">embed · provider: vimeo</span>', $this->pageView('::embed{provider=vimeo id=1 url="https://evil.example"}'));
        self::assertStringContainsString('<span class="nowo-wiki-directive__text">embed</span>', $this->pageView('::embed{id=1}'));
    }

    public function testStoredHtmlIframesStayStripped(): void
    {
        $sanitizer = $this->sanitizer();

        self::assertStringNotContainsString('<iframe', $sanitizer->sanitize('<p>a</p><iframe src="https://evil.example/x"></iframe>'));
        self::assertStringNotContainsString('<iframe', $sanitizer->sanitize('<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>'));
        self::assertStringNotContainsString('srcdoc', $sanitizer->sanitize('<iframe srcdoc="x" src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"></iframe>'));
        self::assertStringNotContainsString('sandbox', $sanitizer->sanitize('<iframe sandbox="allow-scripts" src="https://evil.example/x"></iframe>'));
        // A forged embed frame or placeholder in stored HTML is never framed: no token of this request names it.
        $forged = (new WikiHtmlTwigExtension($sanitizer, previewFrames: $this->frames))->sanitize('<div class="nowo-wiki-embed__box"><span class="nowo-wiki-file-frame nowo-wiki-file-frame--' . str_repeat('a', 32) . '"></span></div>' . str_replace('https://www.youtube-nocookie.com', 'https://evil.example', self::FRAME));
        self::assertStringNotContainsString('<iframe', $forged);
        // Stored HTML never brings the embed sandbox along: the sanitizer keeps no sandbox / allow / loading attribute.
        $legacy = $sanitizer->sanitize(self::FRAME);
        self::assertStringNotContainsString('sandbox', $legacy);
        self::assertStringNotContainsString('allow=', $legacy);
    }

    public function testOutsideThePageViewAnEmbedIsALinkCard(): void
    {
        $renderer = $this->renderer();
        $html     = $this->sanitizer()->sanitize($renderer->renderForViewer(self::VIDEO));

        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringNotContainsString('nowo-wiki-file-frame', $html);
        self::assertStringContainsString('nowo-wiki-embed--link', $html);
        self::assertStringContainsString('<a class="nowo-wiki-embed__link" href="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ" rel="nofollow noopener noreferrer">Video</a>', $html);

        // Never hydrated (the REST API view): a link card too, even inside withEmbedFrames().
        $api = $this->frames->withoutFrames(fn (): string => $this->frames->withEmbedFrames(static fn (): string => $renderer->renderForViewer(self::VIDEO)));
        self::assertStringContainsString('nowo-wiki-embed__link', $api);
        self::assertStringNotContainsString('nowo-wiki-file-frame', $api);
    }

    public function testThePublicRenderIsALink(): void
    {
        $html = $this->sanitizer()->sanitize($this->renderer()->renderForPublic(self::VIDEO));

        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringNotContainsString('nowo-wiki-file-frame', $html);
        self::assertStringContainsString('<div class="nowo-md-directive nowo-md-directive--leaf nowo-wiki-directive nowo-wiki-embed nowo-wiki-embed--link" data-directive="embed"><a class="nowo-wiki-embed__link" href="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ" rel="nofollow noopener noreferrer">Video</a></div>', $html);
        // Hostile directives stay text there too.
        self::assertStringNotContainsString('href', $this->renderer()->renderForPublic('::embed{provider=youtube id=dQw4w9WgXcQ src="https://evil.example"}'));
        // Without a public environment the neutral one renders for the public: the title only.
        self::assertStringNotContainsString('href', $this->renderer(public: false)->renderForPublic(self::VIDEO));
    }

    public function testTheNeutralCacheKeepsTheTitleWithoutTheUrl(): void
    {
        $html = $this->renderer()->render(self::VIDEO);

        self::assertStringContainsString('<div class="nowo-md-directive nowo-md-directive--leaf nowo-wiki-directive nowo-wiki-embed nowo-wiki-embed--text" data-directive="embed"><span class="nowo-wiki-embed__title">Video</span></div>', $html);
        self::assertStringNotContainsString('youtube', $html);
        self::assertStringNotContainsString('dQw4w9WgXcQ', $html);
    }

    public function testTheProfileOrTheMilkdownSourceGivesTheProviders(): void
    {
        $profiles = self::profiles([self::YOUTUBE]);
        self::assertSame([self::YOUTUBE], (new WikiMilkdownEmbedProviderRegistry($profiles))->embedProviders());

        $source = new class implements EmbedProviderSourceInterface {
            /** @var list<string> */
            public array $asked = [];

            public function embedProviders(string $profile): ?array
            {
                $this->asked[] = $profile;

                return $profile === 'wiki' ? [['title' => 'Runtime'] + WikiEmbedsTest::YOUTUBE] : null;
            }
        };
        self::assertSame('Runtime', (new WikiMilkdownEmbedProviderRegistry($profiles, $source))->embedProviders()[0]['title'] ?? null);
        self::assertSame(['wiki'], $source->asked);

        // A source answering null falls back to the profile; a profile without embeds has none.
        $silent = new class implements EmbedProviderSourceInterface {
            public function embedProviders(string $profile): ?array
            {
                return null;
            }
        };
        self::assertSame([self::YOUTUBE], (new WikiMilkdownEmbedProviderRegistry($profiles, $silent))->embedProviders());
        $bare = new ProfileRegistry(['p' => ['features' => [], 'theme' => 'auto', 'min_height' => '1rem', 'icon_sprite_url' => null, 'icons' => [], 'upload_max_size' => 0, 'upload_accept' => []]], 'p');
        self::assertSame([], (new WikiMilkdownEmbedProviderRegistry($bare))->embedProviders());
        self::assertTrue((new WikiEmbedResolver(new WikiMilkdownEmbedProviderRegistry($bare), $bare))->providers()->isEmpty());
    }

    public function testInvalidHostEntriesAreDropped(): void
    {
        $registry = new class implements WikiEmbedProviderRegistryInterface {
            public function embedProviders(): array
            {
                return [
                    'not a map',
                    ['name' => 'evil', 'match' => '^https://evil\.example/(\w+)', 'id' => '\w+', 'template' => 'javascript:alert({id})'],
                    WikiEmbedsTest::YOUTUBE,
                    ['title' => 'Duplicate'] + WikiEmbedsTest::YOUTUBE,
                ];
            }
        };
        $resolver = $this->resolver($registry);

        self::assertSame(['youtube'], array_map(static fn (EmbedProvider $p): string => $p->name, $resolver->providers()->all()));
        self::assertStringContainsString('title="Video"', $this->pageView(self::VIDEO, $this->renderer($resolver)));
        self::assertStringNotContainsString('<iframe', $this->pageView('::embed{provider=evil id=x}', $this->renderer($resolver)));
    }

    public function testAFailingRegistryReadsAsText(): void
    {
        $registry = new class implements WikiEmbedProviderRegistryInterface {
            public function embedProviders(): array
            {
                throw new RuntimeException('database down: secret');
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string|Stringable, array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, $message, $context];
            }
        };
        $resolver = new WikiEmbedResolver($registry, null, null, $logger);
        $html     = $this->pageView(self::VIDEO, $this->renderer($resolver));

        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringContainsString('embed · provider: youtube', $html);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame(['class' => RuntimeException::class], $logger->records[0][2]);
        self::assertStringNotContainsString('secret', (string) $logger->records[0][1]);
    }

    public function testTheRegistryIsAskedOncePerDocumentWithAnEmbed(): void
    {
        $registry = new class implements WikiEmbedProviderRegistryInterface {
            public int $calls = 0;

            public function embedProviders(): array
            {
                ++$this->calls;

                return [WikiEmbedsTest::YOUTUBE];
            }
        };
        $renderer = $this->renderer($this->resolver($registry));

        $renderer->renderForViewer("# Plain page\n\nNo embed here.");
        self::assertSame(0, $registry->calls);
        $html = $this->pageView(self::VIDEO . "\n\n" . self::VIDEO . "\n\n::embed{provider=youtube id=aaaaaaaaaaa}", $renderer);
        self::assertSame(1, $registry->calls);
        self::assertSame(3, substr_count($html, '<iframe'));
    }

    public function testTheListenerOnlyMarksEmbedDirectives(): void
    {
        $document = new Document();
        $embed    = new LeafDirective('embed', '', ['provider' => 'youtube', 'id' => 'dQw4w9WgXcQ']);
        $other    = new LeafDirective('file', '', ['href' => '/x']);
        $document->appendChild($embed);
        $document->appendChild($other);

        $this->resolver()->onDocumentParsed(new DocumentParsedEvent($document));

        self::assertTrue(WikiEmbedRenderer::supports($embed));
        self::assertFalse(WikiEmbedRenderer::supports($other));
        self::assertFalse($other->data->has(WikiEmbedResolver::DATA));
        // Without the resolver (Milkdown < 1.20 or embeds off) ::embed is any other directive.
        self::assertFalse(WikiEmbedRenderer::supports(new LeafDirective('embed', '', ['provider' => 'youtube', 'id' => 'dQw4w9WgXcQ'])));
    }

    public function testWithoutEmbedsTheDirectiveReadsAsBefore(): void
    {
        $renderer = new MilkdownWikiMarkdownRenderer([], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver());

        $html = $renderer->renderForViewer(self::VIDEO);
        self::assertStringNotContainsString('nowo-wiki-embed', $html);
        self::assertStringContainsString('data-directive="embed"', $html);
    }

    public function testFramesAreBoundedAndResetBetweenRequests(): void
    {
        $frame = WikiEmbedRenderer::frame($this->resolver()->providers()->resolve('youtube', 'dQw4w9WgXcQ') ?? self::fail('resolved'));
        self::assertSame(self::FRAME, $frame);

        // Outside withEmbedFrames() an embed frame gets no placeholder; a foreign iframe never does.
        self::assertNull($this->frames->placeholder($frame));
        self::assertNull($this->frames->withEmbedFrames(fn (): ?string => $this->frames->placeholder('<iframe src="https://evil.example"></iframe>')));
        self::assertNull($this->frames->withEmbedFrames(fn (): ?string => $this->frames->placeholder(str_replace('allow-presentation', 'allow-presentation allow-top-navigation', $frame))));

        $this->frames->withEmbedFrames(function () use ($frame): void {
            for ($i = 0; $i < WikiFilePreviewFrames::MAX_FRAMES; ++$i) {
                self::assertNotNull($this->frames->placeholder($frame));
            }
            self::assertNull($this->frames->placeholder($frame));
        });

        // At the cap the page view reads the embed as a link card.
        $html = $this->pageView(self::VIDEO);
        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringContainsString('nowo-wiki-embed__link', $html);

        $this->frames->reset();
        self::assertStringContainsString(self::FRAME, $this->pageView(self::VIDEO));
    }

    public function testBehindAnHttpProxyTheHttpsHostIsAnOwnOriginToo(): void
    {
        // Behind a TLS-terminating proxy without trusted_proxies the request reads as http; the https template is still own.
        $proxied  = ['name' => 'proxied', 'match' => '^https://wiki\.example\.com/f/([\w-]{1,40})', 'id' => '[\w-]{1,40}', 'template' => 'https://wiki.example.com/f/{id}', 'title' => 'Proxied'];
        $profiles = self::profiles([self::YOUTUBE, $proxied], []);
        $renderer = $this->renderer($this->resolver(profiles: $profiles, requestUrl: 'http://wiki.example.com/tools/wiki'));

        $html = $this->pageView('::embed{provider=proxied id=file-1}', $renderer);
        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringNotContainsString('nowo-wiki-embed__link', $html);
        self::assertStringContainsString('embed · provider: proxied', $html);

        $proxiedPort = ['template' => 'https://wiki.example.com:8443/f/{id}'] + $proxied;
        $port        = $this->renderer($this->resolver(profiles: self::profiles([self::YOUTUBE, $proxiedPort], []), requestUrl: 'http://wiki.example.com:8443/tools/wiki'));
        self::assertStringNotContainsString('<iframe', $this->pageView('::embed{provider=proxied id=file-1}', $port));
        // Another host still frames.
        self::assertStringContainsString(self::FRAME, $this->pageView(self::VIDEO, $renderer));
    }

    public function testOwnOriginsOfEveryProfileCount(): void
    {
        $profile = static fn (array $ownOrigins): array => [
            'features'        => [],
            'theme'           => 'auto',
            'min_height'      => '12rem',
            'icon_sprite_url' => null,
            'icons'           => [],
            'upload_max_size' => 0,
            'upload_accept'   => [],
            'embeds'          => ['providers' => [self::YOUTUBE, self::OWN], 'own_origins' => $ownOrigins],
        ];
        $profiles = new ProfileRegistry(['wiki' => $profile([]), 'comments' => $profile(['https://wiki.example.com']), 'plain' => ['features' => []]], 'wiki');
        $renderer = $this->renderer($this->resolver(profiles: $profiles));

        self::assertStringNotContainsString('<iframe', $this->pageView('::embed{provider=own id=report-1}', $renderer));
        self::assertStringContainsString(self::FRAME, $this->pageView(self::VIDEO, $renderer));
    }

    public function testOnlyTheFirstFiftyEmbedsOfADocumentFrame(): void
    {
        $markdown = implode("\n\n", array_fill(0, WikiEmbedResolver::MAX_FRAMES_PER_DOCUMENT + 2, self::VIDEO));
        $html     = $this->pageView("::embed{provider=nope id=x}\n\n" . $markdown);

        self::assertSame(WikiEmbedResolver::MAX_FRAMES_PER_DOCUMENT, substr_count($html, '<iframe'));
        self::assertSame(2, substr_count($html, 'nowo-wiki-embed__link'));
        self::assertSame(1, substr_count($html, 'nowo-wiki-embed--invalid'));
    }

    public function testWithEmbedFramesUnwindsWhenTheRenderThrows(): void
    {
        $frame = WikiEmbedRenderer::frame($this->resolver()->providers()->resolve('youtube', 'dQw4w9WgXcQ') ?? self::fail('resolved'));
        try {
            $this->frames->withEmbedFrames(static function (): never {
                throw new RuntimeException('render failed');
            });
            self::fail('the render exception is rethrown');
        } catch (RuntimeException $e) {
            self::assertSame('render failed', $e->getMessage());
        }

        // The scope is closed again: outside withEmbedFrames() an embed frame gets no placeholder.
        self::assertNull($this->frames->placeholder($frame));
        self::assertNotNull($this->frames->withEmbedFrames(fn (): ?string => $this->frames->placeholder($frame)));
    }
}
