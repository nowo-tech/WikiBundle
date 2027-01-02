<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Template;

use DateTimeImmutable;
use DateTimeInterface;
use Nowo\WikiBundle\Template\WikiTemplateContext;
use Nowo\WikiBundle\Template\WikiTemplatePlaceholderResolverInterface;
use Nowo\WikiBundle\Template\WikiTemplateRenderer;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Ui\WikiDateFormatterInterface;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function implode;
use function ini_get;
use function ini_set;
use function str_repeat;

/**
 * 2.19 (WK-TEMPLATES, design §3): one pass, built-ins first, code left alone byte for byte, values escaped, the budget,
 * the resolver's failures contained.
 */
final class WikiTemplateRendererTest extends TestCase
{
    public function testBuiltInsVariablesAndUnknownNames(): void
    {
        $out = (new WikiTemplateRenderer())->render('Postmortem {{date}} {{ incident.id }}', "# {{title}}\nBy {{author}} in {{space}} at {{time}} ({{datetime}}) {{unknown}} {{ incident.id }}", null, $this->context(['incident.id' => 'INC-7']));

        self::assertSame('Postmortem 2027-01-02 INC-7', $out['title']);
        self::assertSame("# Postmortem 2027\\-01\\-02 INC\\-7\nBy Ana in Engineering at 09\\:30 (2027\\-01\\-02 09\\:30) {{unknown}} INC\\-7", $out['body']);
    }

    public function testTheTitlePlaceholderInTheTitleStaysAndAGivenTitleIsNeverScanned(): void
    {
        $renderer = new WikiTemplateRenderer();

        self::assertSame('{{title}} of {{space}}', $renderer->render('{{title}} of {{space}}', '', '{{title}} of {{space}}', $this->context())['title']);
        self::assertSame('{{title}} Engineering', $renderer->render('{{title}} {{space}}', '', null, $this->context())['title']);
        self::assertSame('Given {{date}}', $renderer->render('x', '{{title}}', "  Given\n{{date}} ", $this->context())['title']);
    }

    public function testABuiltInCannotBeShadowed(): void
    {
        $out = (new WikiTemplateRenderer())->render('t', '{{space}} {{author}}', null, $this->context(['space' => 'Other', 'author' => 'Eve']));

        self::assertSame('Engineering Ana', $out['body']);
    }

    public function testCodeIsLeftByteForByte(): void
    {
        $body = implode("\n", [
            'Text {{space}}',
            '```',
            '{{space}}',
            '```',
            '    indented {{space}}',
            "\ttab {{space}}",
            '- list',
            '    continuation {{space}}',
            'Inline `{{space}}` and ``{{ space }}``',
            '<!-- {{space}} -->',
            '~~~php',
            '{{space}}',
            '~~~',
            'End {{space}}',
        ]);
        $expected = implode("\n", [
            'Text Engineering',
            '```',
            '{{space}}',
            '```',
            '    indented {{space}}',
            "\ttab {{space}}",
            '- list',
            '    continuation {{space}}',
            'Inline `{{space}}` and ``{{ space }}``',
            '<!-- {{space}} -->',
            '~~~php',
            '{{space}}',
            '~~~',
            'End Engineering',
        ]);

        self::assertSame($expected, (new WikiTemplateRenderer())->render('t', $body, null, $this->context())['body']);
        self::assertSame(2, (new WikiTemplateRenderer())->count('t', $body));
        self::assertSame(3, (new WikiTemplateRenderer())->count('{{a}}', $body));
    }

    public function testSegmentsJoinBackToTheBody(): void
    {
        $body = "a `b` c\n```\nopen fence {{x}}";

        self::assertSame([[false, 'a '], [true, '`b`'], [false, " c\n"], [true, "```\nopen fence {{x}}"]], WikiTemplateRenderer::segments($body));
        self::assertSame([[false, '']], WikiTemplateRenderer::segments(''));
        self::assertSame([[true, '`x`']], WikiTemplateRenderer::segments('`x`'));
    }

    public function testAPcreFailureFailsClosed(): void
    {
        // Audit ZWC I-2: a PCRE limit hit while splitting the body leaves the whole body as written (nothing filled).
        $body      = "{{date}} text\n```\n" . str_repeat("line {{date}}\n", 200) . "```\n{{author}}";
        $renderer  = new WikiTemplateRenderer();
        $context   = $this->context();
        $backtrack = ini_get('pcre.backtrack_limit');
        $jit       = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            self::assertSame([[true, $body]], WikiTemplateRenderer::segments($body));
            self::assertSame($body, $renderer->render('T', $body, null, $context)['body']);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrack);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function testValuesAreEscapedOneLineAndCut(): void
    {
        $value = "<script>alert(1)</script> & [link](javascript:x) *b* \n# h \u{2028}x";
        $out   = (new WikiTemplateRenderer())->render('{{v}}', '{{v}}', null, $this->context(['v' => $value]));

        self::assertSame('&lt;script&gt;alert\\(1\\)&lt;\\/script&gt; &amp; \\[link\\]\\(javascript\\:x\\) \\*b\\*  \\# h  x', $out['body']);
        self::assertSame('<script>alert(1)</script> & [link](javascript:x) *b*  # h  x', $out['title']);

        $long = (new WikiTemplateRenderer())->render('t', '{{v}}', null, $this->context(['v' => str_repeat('é', 1200)]));
        self::assertSame(str_repeat('é', WikiTemplateRenderer::MAX_VALUE), $long['body']);

        $title = (new WikiTemplateRenderer())->render('{{v}}', '', null, $this->context(['v' => str_repeat('a', 300)]));
        self::assertSame(str_repeat('a', 255), $title['title']);
    }

    public function testTheBudgetAndLongNamesLeavePlaceholdersAsWritten(): void
    {
        $renderer = new WikiTemplateRenderer(2);
        $out      = $renderer->render('{{space}}', '{{space}} {{space}} {{space}}', null, $this->context());
        self::assertSame('Engineering', $out['title']);
        self::assertSame('Engineering {{space}} {{space}}', $out['body']);

        $name = str_repeat('a', 65);
        self::assertSame('{{' . $name . '}}', (new WikiTemplateRenderer())->render('t', '{{' . $name . '}}', null, $this->context([$name => 'x']))['body']);
        self::assertSame('{{space}}', (new WikiTemplateRenderer(-1))->render('t', '{{space}}', null, $this->context())['body']);
    }

    public function testTheResolverIsAskedOncePerNameAndItsFailuresAreContained(): void
    {
        $resolver = new class implements WikiTemplatePlaceholderResolverInterface {
            /** @var list<string> */
            public array $asked = [];

            public function resolve(string $name, WikiTemplateContext $ctx): ?string
            {
                $this->asked[] = $name;
                if ($name === 'boom') {
                    throw new RuntimeException('secret value in the message');
                }

                return $name === 'ticket' ? 'T-' . $ctx->templateKey : null;
            }
        };
        $logger = new RecordingLogger();
        $out    = (new WikiTemplateRenderer(logger: $logger))->render('{{ticket}} {{boom}}', '{{ticket}} {{ticket}} {{boom}} {{boom}} {{none}}', null, $this->context(), $resolver);

        self::assertSame('T-k1 {{boom}}', $out['title']);
        self::assertSame('T\\-k1 T\\-k1 {{boom}} {{boom}} {{none}}', $out['body']);
        self::assertSame(['ticket', 'boom', 'none'], $resolver->asked);
        self::assertCount(1, $logger->records);
        self::assertSame(['bundle' => 'nowo_wiki', 'placeholder' => 'boom'], $logger->records[0]['context']);
    }

    public function testTheHostDateFormatter(): void
    {
        $formatter = new class implements WikiDateFormatterInterface {
            public function format(DateTimeInterface $at, string $kind): string
            {
                return $kind . ':' . $at->format('d/m/Y');
            }
        };
        $out = (new WikiTemplateRenderer(dateFormatter: $formatter))->render('{{date}}', '{{datetime}}', null, $this->context());

        self::assertSame('date:02/01/2027', $out['title']);
        self::assertSame('datetime\\:02\\/01\\/2027', $out['body']);
    }

    /**
     * @param array<string, string> $variables
     */
    private function context(array $variables = []): WikiTemplateContext
    {
        return new WikiTemplateContext('s-1', 'Engineering', WikiUserRef::ofId(TestUser::class, 'u-1'), 'Ana', 'en', new DateTimeImmutable('2027-01-02 09:30:00'), $variables, 'k1');
    }
}
