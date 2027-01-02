<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Template;

use InvalidArgumentException;
use Nowo\WikiBundle\Entity\WikiPageTemplate;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Template\WikiTemplateDefinition;
use Nowo\WikiBundle\Template\WikiTemplateInput;
use Nowo\WikiBundle\Template\WikiTemplateInvalidException;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.19 (WK-TEMPLATES): the shapes a template must have — the input of a space template, the definition of a host
 * template — and the table entity (the schema of `<prefix>_page_templates`; the store writes it through DBAL).
 */
final class WikiTemplateShapesTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'empty title' => ['  ', 'x', null, 'title'];
        yield 'long title' => [str_repeat('a', 256), 'x', null, 'title'];
        yield 'control in the title' => ["A\u{202E}B", 'x', null, 'title'];
        yield 'purpose' => ['T', 'x', 'Bad Purpose', 'purpose'];
        yield 'body' => ['T', "\xff", null, 'body'];
    }

    #[DataProvider('invalidInputs')]
    public function testAnInvalidInputNamesItsField(string $title, string $body, ?string $purpose, string $field): void
    {
        try {
            new WikiTemplateInput($title, $body, null, $purpose);
            self::fail('Accepted.');
        } catch (WikiTemplateInvalidException $exception) {
            self::assertSame($field, $exception->field);
        }
    }

    public function testAValidInputIsTrimmed(): void
    {
        $input = new WikiTemplateInput('  Weekly  ', 'Body', 'tabler:home', 'weekly');

        self::assertSame('Weekly', $input->title);
        self::assertSame('weekly', $input->purpose);
        self::assertSame('too_many_placeholders', (new WikiTemplateInvalidException(WikiTemplateInvalidException::TOO_MANY_PLACEHOLDERS))->getMessage());
    }

    public function testAHostDefinitionChecksItsKeyAndPurpose(): void
    {
        self::assertSame('postmortem', (new WikiTemplateDefinition('postmortem', 'T', 'x', purpose: 'postmortem'))->purpose);
        foreach ([['Bad key', null], ['ok', 'Bad Purpose']] as [$key, $purpose]) {
            try {
                new WikiTemplateDefinition($key, 'T', 'x', null, $purpose);
                self::fail('Accepted ' . $key);
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testTheTableEntity(): void
    {
        $space    = new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't');
        $user     = new TestUserEntity('ana');
        $template = new WikiPageTemplate($space, 3, 'Weekly', '## Notes', 'tabler:home', 'weekly', $user);

        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $template->getId());
        self::assertSame($space, $template->getSpace());
        self::assertSame(3, $template->getSlot());
        self::assertSame('Weekly', $template->getTitle());
        self::assertSame('tabler:home', $template->getIcon());
        self::assertSame('weekly', $template->getPurpose());
        self::assertSame('## Notes', $template->getBodyMarkdown());
        self::assertSame($user, $template->getCreatedBy());
        self::assertSame($template->getCreatedAt(), $template->getUpdatedAt());
        self::assertSame(1, $template->getVersion());
    }
}
