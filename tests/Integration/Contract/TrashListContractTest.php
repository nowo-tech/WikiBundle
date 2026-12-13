<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Integration\Contract;

use DateTimeImmutable;
use DateTimeInterface;
use Nowo\UiKitBundle\Test\PageContractTestCase;
use Nowo\UiKitBundle\Test\PageFixture;
use Nowo\WikiBundle\Tests\Support\PageFixtures;
use Nowo\WikiBundle\Ui\WikiDateFormatterInterface;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\Ui\WikiPages;

use function substr_count;

/**
 * 2.6: the space trash is a UiKit list like the host's Trash (columns, sortable headers, phone cards, row actions) and
 * prints its dates through `web_ui.date_formatter`; the history prints `<time datetime>`.
 */
final class TrashListContractTest extends PageContractTestCase
{
    use WikiContractEnvironment;

    public static function pageFixtures(): iterable
    {
        yield 'trash (rows)' => new PageFixture('@NowoWikiBundle/manage/trash.html.twig', self::trash(true));
        yield 'trash (empty)' => new PageFixture('@NowoWikiBundle/manage/trash.html.twig', self::trash(false));
    }

    public function testTheTrashIsASortableListWithPhoneCardsAndHostFormattedDates(): void
    {
        $html = $this->createTwig()->render('@NowoWikiBundle/manage/trash.html.twig', self::trash(true));

        foreach (['Item', 'Pages', 'Deleted by', 'Deleted', 'Deleted for good on'] as $label) {
            self::assertStringContainsString($label, $html);
        }
        self::assertSame(5, substr_count($html, 'data-sortable'));
        self::assertStringContainsString('data-nowo-ui-phone="primary"', $html);
        self::assertStringContainsString('data-nowo-ui-phone="meta"', $html);
        self::assertStringContainsString('<span class="nowo-wiki-trash__title">Plan</span>', $html);
        self::assertStringContainsString('data-testid="wiki-trash-path">Ops / Runbooks</span>', $html);
        // The host's text, the raw instant behind it.
        self::assertStringContainsString('<time datetime="2026-12-02T17:41:00+00:00" data-testid="wiki-trash-deleted">datetime:02/12/2026</time>', $html);
        self::assertStringContainsString('<time datetime="2027-01-01T17:41:00+00:00" data-testid="wiki-trash-purge-on">date:01/01/2027</time>', $html);
        self::assertStringContainsString('data-sort-value="1796233260"', $html);
        // Restore first, Delete for good last, as UiKit row actions.
        self::assertSame(2, substr_count($html, 'data-testid="wiki-trash-restore"'));
        self::assertLessThan(strpos($html, 'data-testid="wiki-trash-purge"'), strpos($html, 'data-testid="wiki-trash-restore"'));
        // No retention date, nobody recorded: a muted dash, no <time>.
        self::assertSame(1, substr_count($html, 'data-testid="wiki-trash-purge-on"'));
        self::assertStringContainsString('Editor ab12', $html);
    }

    public function testTheEmptyTrashSaysSoThroughTheEmptyState(): void
    {
        $html = $this->createTwig()->render('@NowoWikiBundle/manage/trash.html.twig', self::trash(false));

        self::assertStringContainsString('The trash is empty.', $html);
        self::assertStringNotContainsString('data-testid="wiki-trash-item"', $html);
    }

    public function testTheHistoryDateIsATimeElement(): void
    {
        $html = $this->createTwig()->render('@NowoWikiBundle/manage/page_history.html.twig', PageFixtures::history());

        self::assertSame(1, preg_match('#<td class="[^"]*" data-label="Created"><time datetime="\d{4}-\d{2}-\d{2}T[^"]+">\d{4}-\d{2}-\d{2} \d{2}:\d{2}</time></td>#', $html));
        self::assertStringContainsString('data-required="1" data-nowo-ui-phone="primary" data-wiki-revision', $html);
    }

    /**
     * @return array<string, mixed>
     */
    private static function trash(bool $rows): array
    {
        $formatter = new class implements WikiDateFormatterInterface {
            public function format(DateTimeInterface $at, string $kind): string
            {
                return $kind . ':' . $at->format('d/m/Y');
            }
        };
        $routes  = PageFixtures::routes() + ['space_trash' => ['path' => '/t', 'name' => 'nowo_wiki_space_trash'], 'trash_restore' => ['path' => '/r', 'name' => 'nowo_wiki_trash_restore'], 'trash_purge' => ['path' => '/p', 'name' => 'nowo_wiki_trash_purge']];
        $factory = new WikiPageFactory(PageFixtures::urlGenerator(), $routes, new WikiPages(), dateFormatter: $formatter);
        $at      = new DateTimeImmutable('2026-12-02 17:41:00+00:00');
        $form    = PageFixtures::postForm('wiki_trash_restore_b1');

        return $factory->context($factory->trash(PageFixtures::space('eng', 'Engineering'), $rows ? [
            ['title' => 'Plan', 'deleted' => $at, 'pages' => 3, 'restore' => $form, 'purge' => true, 'batch' => 'b1', 'purge_on' => $at->modify('+30 days'), 'path' => 'Ops / Runbooks', 'deleted_by' => 'Editor ab12'],
            ['title' => 'Old', 'deleted' => $at, 'pages' => 1, 'restore' => $form, 'purge' => false, 'batch' => 'b2'],
        ] : [], 30));
    }
}
