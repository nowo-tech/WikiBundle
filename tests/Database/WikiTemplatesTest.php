<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\DependencyInjection\Configuration;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiPageCreatedFromTemplateEvent;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Event\WikiTemplateEvent;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRevisionRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiSpaceRepository;
use Nowo\WikiBundle\Security\AllowAllWikiAccessChecker;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageMoveException;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiPageServiceInterface;
use Nowo\WikiBundle\Service\WikiQuotaGate;
use Nowo\WikiBundle\Service\WikiSlugTakenException;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\Template\WikiPreparedPage;
use Nowo\WikiBundle\Template\WikiTemplateContext;
use Nowo\WikiBundle\Template\WikiTemplateDefinition;
use Nowo\WikiBundle\Template\WikiTemplateInput;
use Nowo\WikiBundle\Template\WikiTemplateInvalidException;
use Nowo\WikiBundle\Template\WikiTemplateLimitException;
use Nowo\WikiBundle\Template\WikiTemplateNotFoundException;
use Nowo\WikiBundle\Template\WikiTemplatePlaceholderResolverInterface;
use Nowo\WikiBundle\Template\WikiTemplateProviderInterface;
use Nowo\WikiBundle\Template\WikiTemplatePurposeTakenException;
use Nowo\WikiBundle\Template\WikiTemplateQuotaException;
use Nowo\WikiBundle\Template\WikiTemplateRenderer;
use Nowo\WikiBundle\Template\WikiTemplates;
use Nowo\WikiBundle\Template\WikiTemplateScope;
use Nowo\WikiBundle\Template\WikiTemplateSummary;
use Nowo\WikiBundle\Template\WikiTemplateVersionConflictException;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_map;
use function count;
use function str_repeat;
use function strtoupper;

/**
 * 2.19 (WK-TEMPLATES): the template service over the real store on SQLite, MySQL, MariaDB and PostgreSQL: the CRUD with
 * its version CAS, the slot cap and the purpose key; the host providers; the rights (every refusal is "not found");
 * "New page from a template" with and without the page tree; Save as template; the privacy export and erasure.
 */
final class WikiTemplatesTest extends TestCase
{
    private EntityManager $em;

    private WikiSpace $space;

    private WikiSpace $other;

    private TestUserEntity $ana;

    private EventDispatcher $dispatcher;

    /** @var list<array{string, object}> */
    private array $events = [];

    /** @var Closure(WikiAction, WikiSpace, ?WikiPage): bool */
    private Closure $decide;

    /** @var list<WikiTemplateProviderInterface> */
    private array $providers = [];

    protected function setUp(): void
    {
        $this->em  = WikiTestDatabase::create();
        $this->ana = (new TestUserEntity('u-ana'))->withDisplayName('Ana Pérez');
        $this->em->persist($this->ana);
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        $this->other = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::Team, 'team-2');
        $this->em->persist($this->space);
        $this->em->persist($this->other);
        $this->em->flush();
        $this->decide     = static fn (): bool => true;
        $this->dispatcher = new EventDispatcher();
        foreach ([WikiEvents::TEMPLATE_CREATED, WikiEvents::TEMPLATE_UPDATED, WikiEvents::TEMPLATE_DELETED, WikiEvents::PAGE_CREATED_FROM_TEMPLATE] as $name) {
            $this->dispatcher->addListener($name, function (object $event) use ($name): void {
                $this->events[] = [$name, $event];
            });
        }
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
    }

    public function testCreateListUpdateAndDelete(): void
    {
        $templates = $this->templates();
        $created   = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('Runbook {{date}}', "# Steps\n{{author}}", 'tabler:book', 'runbook'), $this->ref());
        $second    = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('Agenda', 'x'), $this->ref());

        self::assertSame(WikiTemplateSummary::SOURCE_SPACE, $created->source);
        self::assertSame(1, $created->version);
        self::assertSame(['Agenda', 'Runbook {{date}}'], array_map(static fn (WikiTemplateSummary $s): string => $s->title, $templates->templates($this->space->getId(), $this->ref())));
        self::assertSame([], $templates->templates($this->other->getId(), $this->ref()));
        self::assertSame("# Steps\n{{author}}", $templates->template($this->space->getId(), $created->key, $this->ref())?->bodyMarkdown);
        self::assertNull($templates->template($this->other->getId(), $created->key, $this->ref()), 'a template id of another space is not found');
        self::assertNull($templates->template($this->space->getId(), 'not-a-uuid', $this->ref()));
        self::assertNull($templates->template($this->space->getId(), 'host:none', $this->ref()));
        self::assertSame($created->key, $templates->findByPurpose($this->space->getId(), 'runbook', $this->ref())?->key);
        self::assertNull($templates->findByPurpose($this->space->getId(), 'Bad Purpose', $this->ref()));
        self::assertNull($templates->findByPurpose($this->space->getId(), 'none', $this->ref()));

        $updated = $templates->updateTemplate($this->space->getId(), $created->key, new WikiTemplateInput('Runbook', 'y', null, 'ops-runbook'), 1, $this->ref());
        self::assertSame(2, $updated->version);
        self::assertSame('ops-runbook', $updated->purpose);
        try {
            $templates->updateTemplate($this->space->getId(), $created->key, new WikiTemplateInput('Stale', 'z'), 1, $this->ref());
            self::fail('A stale version is a conflict.');
        } catch (WikiTemplateVersionConflictException $exception) {
            self::assertSame(2, $exception->currentVersion);
        }
        try {
            $templates->updateTemplate($this->space->getId(), $second->key, new WikiTemplateInput('Agenda', 'x', null, 'ops-runbook'), 1, $this->ref());
            self::fail('A taken purpose is refused.');
        } catch (WikiTemplatePurposeTakenException) {
        }

        self::assertTrue($templates->deleteTemplate($this->space->getId(), $created->key, $this->ref()));
        self::assertFalse($templates->deleteTemplate($this->space->getId(), $created->key, $this->ref()));
        self::assertFalse($templates->deleteTemplate($this->space->getId(), 'nope', $this->ref()));
        try {
            $templates->updateTemplate($this->space->getId(), $created->key, new WikiTemplateInput('Gone', 'x'), 2, $this->ref());
            self::fail('A deleted template is not found.');
        } catch (WikiTemplateNotFoundException) {
        }
        try {
            $templates->updateTemplate($this->space->getId(), 'nope', new WikiTemplateInput('Gone', 'x'), 1, $this->ref());
            self::fail('A malformed id is not found.');
        } catch (WikiTemplateNotFoundException) {
        }

        self::assertSame([WikiEvents::TEMPLATE_CREATED, WikiEvents::TEMPLATE_CREATED, WikiEvents::TEMPLATE_UPDATED, WikiEvents::TEMPLATE_DELETED], array_map(static fn (array $e): string => $e[0], $this->events));
        $event = $this->events[0][1];
        self::assertInstanceOf(WikiTemplateEvent::class, $event);
        self::assertSame($this->space->getId(), $event->spaceId);
        self::assertSame('u-ana', $event->actorRef->id);
        self::assertNull($event->sourcePageId);
    }

    public function testTheSlotCapThePurposeKeyAndTheChecks(): void
    {
        $templates = $this->templates(maxPerSpace: 2, maxPlaceholders: 2, maxBodyBytes: 1024);
        $first     = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('A', '', null, 'p'), $this->ref());
        try {
            $templates->createTemplate($this->space->getId(), new WikiTemplateInput('B', '', null, 'p'), $this->ref());
            self::fail('A taken purpose is refused.');
        } catch (WikiTemplatePurposeTakenException) {
        }
        $templates->createTemplate($this->space->getId(), new WikiTemplateInput('B', ''), $this->ref());
        try {
            $templates->createTemplate($this->space->getId(), new WikiTemplateInput('C', ''), $this->ref());
            self::fail('The cap holds.');
        } catch (WikiTemplateLimitException $exception) {
            self::assertSame(2, $exception->limit);
        }
        // Another space has its own slots; a deleted template frees its slot.
        $templates->createTemplate($this->other->getId(), new WikiTemplateInput('Other', ''), $this->ref());
        $templates->deleteTemplate($this->space->getId(), $first->key, $this->ref());
        $templates->createTemplate($this->space->getId(), new WikiTemplateInput('C', ''), $this->ref());
        self::assertSame([1, 2], $this->slots($this->space));

        foreach ([
            'icon'         => new WikiTemplateInput('I', '', 'evil:icon'),
            'body'         => new WikiTemplateInput('Big', str_repeat('x', 1025)),
            'placeholders' => new WikiTemplateInput('{{a}}', '{{b}} `{{code}}` {{c}}'),
        ] as $field => $input) {
            try {
                $templates->updateTemplate($this->space->getId(), $first->key, $input, 1, $this->ref());
                self::fail($field);
            } catch (WikiTemplateInvalidException $exception) {
                self::assertSame($field, $exception->field);
            }
        }
        try {
            $this->templates(icons: false)->createTemplate($this->space->getId(), new WikiTemplateInput('I', '', 'tabler:x'), $this->ref());
            self::fail('No icon service: no icon.');
        } catch (WikiTemplateInvalidException $exception) {
            self::assertSame('icon', $exception->field);
        }
    }

    public function testEveryMissingRightIsNotFound(): void
    {
        $stored = $this->templates()->createTemplate($this->space->getId(), new WikiTemplateInput('T', 'x'), $this->ref());
        foreach ([WikiAction::View, WikiAction::Create, WikiAction::Edit] as $missing) {
            $this->decide = static fn (WikiAction $action): bool => $action !== $missing;
            $templates    = $this->templates();
            self::assertSame([], $templates->templates($this->space->getId(), $this->ref()), $missing->name);
            self::assertNull($templates->findByPurpose($this->space->getId(), 'x', $this->ref()));
            self::assertFalse($templates->canUse($this->ana, $this->space));
            $this->assertNotFound(fn (): WikiPreparedPage => $templates->prepare($this->space->getId(), $stored->key, $this->ref()));
            $this->assertNotFound(fn (): WikiTemplateSummary => $templates->createTemplate($this->space->getId(), new WikiTemplateInput('T', 'x'), $this->ref()));
        }
        $this->decide = static fn (WikiAction $action): bool => $action !== WikiAction::Manage;
        $templates    = $this->templates();
        self::assertCount(1, $templates->templates($this->space->getId(), $this->ref()), 'users see them');
        self::assertTrue($templates->canUse($this->ana, $this->space));
        self::assertFalse($templates->canManage($this->ana, $this->space));
        self::assertNull($templates->template($this->space->getId(), $stored->key, $this->ref()));
        $this->assertNotFound(fn (): WikiTemplateSummary => $templates->updateTemplate($this->space->getId(), $stored->key, new WikiTemplateInput('T', 'x'), 1, $this->ref()));
        $this->assertNotFound(fn (): bool => $templates->deleteTemplate($this->space->getId(), $stored->key, $this->ref()));

        $this->decide = static fn (): bool => true;
        foreach (['create' => false, 'edit' => true] as $role => $create) {
            $roles = $this->createStub(WikiAccessCheckerInterface::class);
            $roles->method('canAccess')->willReturn(true);
            $roles->method('canList')->willReturn(true);
            $roles->method('canCreate')->willReturn($create);
            $roles->method('canEdit')->willReturn(!$create);
            $roles->method('canArchive')->willReturn(true);
            self::assertFalse($this->templates(roles: $roles)->canUse($this->ana, $this->space), $role);
        }
        $this->assertNotFound(fn (): WikiTemplateSummary => $this->templates()->createTemplate('no-such-space', new WikiTemplateInput('T', 'x'), $this->ref()));
    }

    public function testHostTemplatesComeAfterTheSpacesFirstProviderWins(): void
    {
        $seen              = [];
        $this->providers[] = $this->provider([
            new WikiTemplateDefinition('postmortem', 'Postmortem {{incident.id}}', "## Timeline\n{{incident.id}} {{date}}", 'tabler:alert-triangle', 'postmortem', 'After an incident'),
            new WikiTemplateDefinition('adr', 'ADR', 'Decision'),
        ], $seen);
        $this->providers[] = $this->provider([new WikiTemplateDefinition('adr', 'Shadowed', 'No'), new WikiTemplateDefinition('zeta', 'Zeta', 'Z')], $seen);
        $templates         = $this->templates();
        $templates->createTemplate($this->space->getId(), new WikiTemplateInput('Mine', 'x', null, 'postmortem'), $this->ref());

        $list = $templates->templates($this->space->getId(), $this->ref(), 'es');
        self::assertSame(['Mine', 'ADR', 'Postmortem {{incident.id}}', 'Zeta'], array_map(static fn (WikiTemplateSummary $s): string => $s->title, $list));
        self::assertSame('host:postmortem', $list[2]->key);
        self::assertTrue($list[2]->isHost());
        self::assertSame('After an incident', $list[2]->description);
        self::assertSame(['es', 'es'], $seen);
        self::assertSame('Mine', $templates->findByPurpose($this->space->getId(), 'postmortem', $this->ref())?->title, 'the space template wins the purpose');
        $hostOnly = $this->templates();
        $this->em->getConnection()->executeStatement("UPDATE wiki_page_templates SET purpose = NULL WHERE title = 'Mine'");
        self::assertSame('host:postmortem', $hostOnly->findByPurpose($this->space->getId(), 'postmortem', $this->ref())?->key, 'without a space template, the host one');
        self::assertNull($hostOnly->findByPurpose($this->space->getId(), 'nobody', $this->ref()));
        $this->em->getConnection()->executeStatement("UPDATE wiki_page_templates SET purpose = 'postmortem' WHERE title = 'Mine'");
        self::assertSame('ADR', $templates->template($this->space->getId(), 'host:adr', $this->ref())?->summary->title);

        $prepared = $templates->prepare($this->space->getId(), 'host:postmortem', $this->ref(), ['incident.id' => 'INC-42', 'Bad' => 'x', 'n' => 1]);
        self::assertSame('Postmortem INC-42', $prepared->title);
        self::assertSame('host:postmortem', $prepared->key);
        self::assertSame('tabler:alert-triangle', $prepared->icon);
        self::assertStringContainsString('INC-42', $prepared->content, 'the escaped value, as the HTML conversion prints it');
        self::assertStringContainsString('<h2>', $prepared->content, 'the TipTap default stores HTML');
        self::assertSame(WikiPageRevision::FORMAT_HTML, $prepared->format);

        $this->assertNotFound(fn (): WikiPreparedPage => $templates->prepare($this->space->getId(), 'host:missing', $this->ref()));

        $other = $this->templates(editorType: Configuration::EDITOR_MARKDOWN)->prepare($this->space->getId(), 'host:postmortem', $this->ref(), [], '  ');
        self::assertSame(WikiPageRevision::FORMAT_MARKDOWN, $other->format);
        self::assertSame('Postmortem {{incident.id}}', $other->title, 'an unknown placeholder stays');
        self::assertStringStartsWith("## Timeline\n{{incident.id}} 2027\\-01\\-02", $other->content);
    }

    public function testTheRenderedTitleFallsBackToTheTemplateTitleAndTheResolverIsUsed(): void
    {
        $resolver = new class implements WikiTemplatePlaceholderResolverInterface {
            public function resolve(string $name, WikiTemplateContext $ctx): ?string
            {
                return $name === 'team' ? 'Core (' . $ctx->locale . ', ' . $ctx->actorLabel . ')' : null;
            }
        };
        $templates = $this->templates(editorType: Configuration::EDITOR_MARKDOWN, resolver: $resolver);
        $stored    = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('{{title}}', '{{team}} {{author}}'), $this->ref());

        $prepared = $templates->prepare($this->space->getId(), $stored->key, $this->ref());
        self::assertSame('{{title}}', $prepared->title);
        self::assertSame('Core \\(en\\, Ana Pérez\\) Ana Pérez', $prepared->content);
        self::assertSame('Given', $templates->prepare($this->space->getId(), $stored->key, $this->ref(), [], 'Given', 'fr')->title);
        self::assertStringStartsWith('Core \\(fr\\,', $templates->prepare($this->space->getId(), $stored->key, $this->ref(), [], null, 'fr')->content);
    }

    public function testCreateFromTemplateWithThePageTree(): void
    {
        $templates = $this->templates(mover: true, editorType: Configuration::EDITOR_MARKDOWN);
        $stored    = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('Weekly {{date}}', 'Notes of {{space}}', 'tabler:calendar'), $this->ref());
        $parent    = $this->pageService()->create($this->space, 'Meetings', '<p>m</p>', $this->ana);
        $this->pageService()->create($this->space, 'Weekly 2027-01-02', 'x', $this->ana, null, null, WikiPageRevision::FORMAT_MARKDOWN);

        $page = $templates->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], $parent->getId());

        self::assertSame('Weekly 2027-01-02', $page->title);
        self::assertSame('weekly-2027-01-02-2', $page->slug, 'the first free slug');
        self::assertSame($parent->getId(), $page->parentId);
        self::assertSame('tabler:calendar', $page->icon);
        $created = $this->em->find(WikiPage::class, $page->id);
        self::assertSame('Notes of Engineering', $created?->getCurrentRevision()?->getContentMarkdown());
        $last = $this->events[count($this->events) - 1];
        self::assertSame(WikiEvents::PAGE_CREATED_FROM_TEMPLATE, $last[0]);
        self::assertInstanceOf(WikiPageCreatedFromTemplateEvent::class, $last[1]);
        self::assertSame([$page->id, $this->space->getId(), $stored->key, 'u-ana'], [$last[1]->pageId, $last[1]->spaceId, $last[1]->templateKey, $last[1]->actorRef->id]);

        // The parent must be an active page of the space the author may create under.
        $archived = $this->pageService()->create($this->space, 'Old', '<p>o</p>', $this->ana);
        $archived->archive();
        $this->em->flush();
        $elsewhere = $this->pageService()->create($this->other, 'There', '<p>t</p>', $this->ana);
        foreach (['missing' => 'no-such-page', 'archived' => $archived->getId(), 'other space' => $elsewhere->getId()] as $case => $parentId) {
            try {
                $templates->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], $parentId);
                self::fail($case);
            } catch (WikiPageNotFoundException $exception) {
                self::assertSame('parent_missing', $exception->getMessage(), $case);
            }
        }
        $this->decide = static fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => $action !== WikiAction::Create || !$page instanceof WikiPage;
        try {
            $this->templates(mover: true)->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], $parent->getId());
            self::fail('No Create under the parent.');
        } catch (WikiPageNotFoundException $exception) {
            self::assertSame('parent_missing', $exception->getMessage());
        }

        // The parent archived after it was checked: the mover, under the space lock, finds it gone.
        $em           = $this->em;
        $this->decide = static function (WikiAction $action, WikiSpace $space, ?WikiPage $page) use ($em, $parent): bool {
            if ($action === WikiAction::Create && $page instanceof WikiPage) {
                $em->getConnection()->executeStatement('UPDATE wiki_pages SET archived_at = updated_at WHERE id = ?', [$parent->getId()]);
            }

            return true;
        };
        try {
            $this->templates(mover: true)->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], $parent->getId());
            self::fail('The parent went away meanwhile.');
        } catch (WikiPageNotFoundException $exception) {
            self::assertSame('parent_missing', $exception->getMessage());
        }
    }

    public function testTheTreeDepthLimitIsTheMoversAnswer(): void
    {
        $templates = $this->templates(mover: true, maxDepth: 1);
        $stored    = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('Child', 'x'), $this->ref());
        $parent    = $this->pageService()->create($this->space, 'Top', '<p>t</p>', $this->ana);

        $this->expectException(WikiPageMoveException::class);
        $templates->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], $parent->getId());
    }

    public function testCreateFromTemplateWithoutThePageTreeTheQuotaAndTheIcon(): void
    {
        $templates = $this->templates();
        $stored    = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('!!!', '# Hi', 'tabler:x'), $this->ref());

        $page = $templates->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], null, 'Chosen title');
        self::assertSame('chosen-title', $page->slug);
        self::assertNull($page->parentId);
        self::assertSame('page', $this->templates()->createFromTemplate($this->space->getId(), $stored->key, $this->ref())->slug, 'a title without a slug');
        self::assertStringContainsString('Hi</h1>', (string) $this->em->find(WikiPage::class, $page->id)?->getCurrentRevision()?->getContentHtml());

        // No icon service: the page has none, and the event is still sent.
        $plain = $this->templates(icons: true, iconsOnCreate: false);
        self::assertNull($plain->createFromTemplate($this->space->getId(), $stored->key, $this->ref(), [], null, 'No icon')->icon);

        $this->dispatcher->addListener(WikiEvents::QUOTA_CHECK, static function (WikiQuotaCheckEvent $event): void {
            self::assertSame(WikiQuotaCheckEvent::PAGE_CREATE, $event->action);
            $event->deny('Plan limit reached');
        });
        $pages = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_pages');
        try {
            $templates->createFromTemplate($this->space->getId(), $stored->key, $this->ref());
            self::fail('The quota refuses.');
        } catch (WikiTemplateQuotaException $exception) {
            self::assertSame('Plan limit reached', $exception->getMessage());
        }
        self::assertSame($pages, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_pages'));
    }

    public function testAFreeSlugTakenMeanwhileIsChosenAgainWithoutThePageTree(): void
    {
        $stored  = $this->templates()->createTemplate($this->space->getId(), new WikiTemplateInput('Race', 'x'), $this->ref());
        $real    = $this->pageService();
        $calls   = 0;
        $service = $this->createMock(WikiPageServiceInterface::class);
        $service->method('create')->willReturnCallback(static function (WikiSpace $space, string $title, string $content, object $author, ?WikiPage $parent, ?string $slug, string $format) use (&$calls, $real): WikiPage {
            if (++$calls === 1) {
                throw new WikiSlugTakenException('taken');
            }

            return $real->create($space, $title, $content, $author, $parent, $slug, $format);
        });

        self::assertSame('race', $this->templates(pageService: $service)->createFromTemplate($this->space->getId(), $stored->key, $this->ref())->slug);
        self::assertSame(2, $calls);

        $always = $this->createMock(WikiPageServiceInterface::class);
        $always->expects(self::exactly(3))->method('create')->willThrowException(new WikiSlugTakenException('taken'));
        $this->expectException(WikiSlugTakenException::class);
        $this->templates(pageService: $always)->createFromTemplate($this->space->getId(), $stored->key, $this->ref());
    }

    public function testAnIconThatCannotBeSetLeavesTheCommittedPageWithoutOne(): void
    {
        $templates = $this->templates(allowedPrefixes: ['tabler', 'lucide']);
        $stored    = $templates->createTemplate($this->space->getId(), new WikiTemplateInput('Lucide', 'x', 'lucide:star'), $this->ref());

        $page = $this->templates(allowedPrefixes: ['tabler'])->createFromTemplate($this->space->getId(), $stored->key, $this->ref());

        self::assertNull($page->icon);
        self::assertNotNull($this->em->find(WikiPage::class, $page->id));
    }

    public function testSaveAsTemplate(): void
    {
        $templates = $this->templates();
        $html      = $this->pageService()->create($this->space, 'Incident review', '<h2>Timeline</h2><p>Write <strong>here</strong></p>', $this->ana);
        $html->setIcon('tabler:flame');
        $this->em->flush();

        $saved = $templates->saveAsTemplate($html->getId(), $this->ref());
        self::assertSame('Incident review', $saved->title);
        self::assertSame('tabler:flame', $saved->icon);
        $body = (string) $templates->template($this->space->getId(), $saved->key, $this->ref())?->bodyMarkdown;
        self::assertStringContainsString('## Timeline', $body);
        self::assertStringContainsString('**here**', $body);
        $event = $this->events[count($this->events) - 1][1];
        self::assertInstanceOf(WikiTemplateEvent::class, $event);
        self::assertSame([$html->getId(), 1], [$event->sourcePageId, $event->sourceRevisionNumber]);

        $markdown = $this->pageService()->create($this->space, 'Notes', "# Notes\n{{keep}}", $this->ana, null, null, WikiPageRevision::FORMAT_MARKDOWN);
        $named    = $templates->saveAsTemplate($markdown->getId(), $this->ref(), 'Named', 'notes');
        self::assertSame(['Named', 'notes'], [$named->title, $named->purpose]);
        // Audit ZWC I-6: an icon no longer allowed (only lucide now; or no icon service) is dropped, not refused.
        self::assertNull($this->templates(allowedPrefixes: ['lucide'])->saveAsTemplate($html->getId(), $this->ref(), 'Lucide only')->icon);
        self::assertNull($this->templates(icons: false)->saveAsTemplate($html->getId(), $this->ref(), 'No icons')->icon);
        self::assertSame("# Notes\n{{keep}}", $templates->template($this->space->getId(), $named->key, $this->ref())?->bodyMarkdown);

        // A page the person may not read, an archived one, a missing one: not found; read rights without Manage: not found.
        $hidden = $this->pageService()->create($this->space, 'Hidden', '<p>h</p>', $this->ana);
        $old    = $this->pageService()->create($this->space, 'Old', '<p>o</p>', $this->ana);
        $old->archive();
        $this->em->flush();
        $hiddenId     = $hidden->getId();
        $this->decide = static fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => $page?->getId() !== $hiddenId;
        foreach ([$hiddenId, $old->getId(), 'no-such-page'] as $pageId) {
            try {
                $this->templates()->saveAsTemplate($pageId, $this->ref());
                self::fail($pageId);
            } catch (WikiPageNotFoundException) {
            }
        }
        $this->decide = static fn (WikiAction $action): bool => $action !== WikiAction::Manage;
        $this->assertNotFound(fn (): WikiTemplateSummary => $this->templates()->saveAsTemplate($html->getId(), $this->ref()));
    }

    public function testTheCreatorIsExportedAndErasedByExactId(): void
    {
        $store = $this->store();
        $this->templates()->createTemplate($this->space->getId(), new WikiTemplateInput('Ana', 'x'), $this->ref());
        $this->templates()->createTemplate($this->other->getId(), new WikiTemplateInput('Ana ops', 'x'), $this->ref());
        $bob = new TestUserEntity('u-bob');
        $this->em->persist($bob);
        $this->em->flush();
        $this->templates()->createTemplate($this->space->getId(), new WikiTemplateInput('Bob', 'x'), WikiUserRefs::fromUser($bob));

        self::assertEqualsCanonicalizing(['Ana', 'Ana ops'], array_map(static fn (array $row): string => $row['title'], $store->createdBy('u-ana')));
        self::assertSame([], $store->createdBy('U-ANA'));
        self::assertSame(0, $store->forgetCreator('nobody'));
        self::assertSame(2, $store->forgetCreator('u-ana'));
        self::assertSame([], $store->createdBy('u-ana'));
        self::assertCount(1, $store->createdBy('u-bob'));
        self::assertSame('wiki_page_templates', $store->table());
    }

    public function testASpaceTemplateAnswersItsPurposeAndEventsNeedNoDeferral(): void
    {
        $seen = [];
        $this->dispatcher->addListener(WikiEvents::TEMPLATE_CREATED, static function () use (&$seen): void {
            $seen[] = 'created';
        });
        $direct = $this->templates(events: 1);
        $stored = $direct->createTemplate($this->space->getId(), new WikiTemplateInput('Weekly', 'x', null, 'weekly'), $this->ref());
        self::assertSame(['created'], $seen, 'sent at once without a deferral');
        self::assertSame($stored->key, $direct->findByPurpose($this->space->getId(), 'weekly', $this->ref())?->key);

        $silent = $this->templates(events: 0);
        $silent->createTemplate($this->space->getId(), new WikiTemplateInput('Quiet', 'x'), $this->ref());
        self::assertSame(['created'], $seen, 'no dispatcher: nothing sent');
    }

    public function testTheFreeSlugIsFoundWithOneRead(): void
    {
        // Audit ZWC-7: `<slug>` and `<slug>-…` of the space in one statement; the suffix is picked in PHP.
        foreach ([[$this->space, 'weekly'], [$this->space, 'weekly-2'], [$this->space, 'weekly-notes'], [$this->other, 'weekly-3']] as [$space, $slug]) {
            $this->em->persist(new WikiPage($space, $slug, $slug));
        }
        $this->em->flush();
        $templates = $this->templates();

        self::assertSame('weekly-3', $templates->freeSlug($this->space, 'Weekly'), 'weekly-3 of another space is not taken here');
        self::assertSame('retro', $templates->freeSlug($this->space, 'Retro'));
        $taken = $this->store()->takenSlugs($this->space->getId(), 'weekly');
        ksort($taken);
        self::assertSame(['weekly' => true, 'weekly-2' => true, 'weekly-notes' => true], $taken);
    }

    public function testTheStoreComparesIdsExactly(): void
    {
        $stored = $this->templates()->createTemplate($this->space->getId(), new WikiTemplateInput('T', 'x', null, 'exact'), $this->ref());

        self::assertNull($this->store()->find($this->space->getId(), strtoupper($stored->key)));
        self::assertNull($this->store()->findByPurpose($this->space->getId(), 'EXACT'));
        self::assertNull($this->store()->find($this->other->getId(), $stored->key));
        self::assertSame([], $this->store()->all(strtoupper($this->space->getId())));
    }

    public function testAnInsertThatKeepsLosingTheRaceIsALockConflict(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('The lost races are simulated with an SQLite trigger; the real race is WikiTemplateStoreRaceTest.');
        }
        // Every insert hits the unique key, as if another request took the slot each time: three attempts, then a conflict.
        $this->em->getConnection()->executeStatement("CREATE TRIGGER wiki_template_race BEFORE INSERT ON wiki_page_templates BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: wiki_page_templates.space_id, wiki_page_templates.slot'); END");

        try {
            $this->store()->insert($this->space->getId(), new WikiTemplateInput('Mine', ''), 'u-ana', 50);
            self::fail('Three lost races are a conflict.');
        } catch (TransientStorageFailure) {
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_templates'));
    }

    private function assertNotFound(Closure $call): void
    {
        try {
            $call();
            self::fail('Expected not found.');
        } catch (WikiTemplateNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param list<WikiTemplateDefinition> $definitions
     * @param list<string> $seen
     */
    private function provider(array $definitions, array &$seen): WikiTemplateProviderInterface
    {
        return new class($definitions, $seen) implements WikiTemplateProviderInterface {
            /**
             * @param list<WikiTemplateDefinition> $definitions
             * @param list<string> $seen
             */
            public function __construct(private readonly array $definitions, private array &$seen)
            {
            }

            public function templates(WikiTemplateScope $scope): iterable
            {
                $this->seen[] = $scope->locale;

                return [...$this->definitions, 'not a definition'];
            }
        };
    }

    /** @return list<int> */
    private function slots(WikiSpace $space): array
    {
        return array_map(intval(...), $this->em->getConnection()->fetchFirstColumn('SELECT slot FROM wiki_page_templates WHERE space_id = ? ORDER BY slot', [$space->getId()]));
    }

    private function ref(): WikiUserRef
    {
        return WikiUserRefs::fromUser($this->ana);
    }

    private function store(): DoctrineWikiTemplateStore
    {
        return new DoctrineWikiTemplateStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
    }

    private function pageService(): WikiPageService
    {
        return new WikiPageService(new DoctrineOrmWikiPageRepository($this->em), new DoctrineOrmWikiPageRevisionRepository($this->em), new WikiSlugger(), new WikiHtmlSanitizer(), new EventDispatcher());
    }

    /**
     * @param list<string> $allowedPrefixes
     */
    private function templates(
        int $maxPerSpace = 50,
        int $maxPlaceholders = 100,
        int $maxBodyBytes = 262144,
        bool $icons = true,
        bool $iconsOnCreate = true,
        bool $mover = false,
        int $maxDepth = 10,
        string $editorType = Configuration::EDITOR_TIPTAP,
        ?WikiTemplatePlaceholderResolverInterface $resolver = null,
        ?WikiAccessCheckerInterface $roles = null,
        ?WikiPageServiceInterface $pageService = null,
        array $allowedPrefixes = ['tabler', 'lucide'],
        int $events = 2,
    ): WikiTemplates {
        $repository  = new DoctrineOrmWikiPageRepository($this->em);
        $runner      = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        $iconService = new WikiPageIconService($repository, $allowedPrefixes, $runner);
        $clock       = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2027-01-02 09:30:00');
            }
        };

        return new WikiTemplates(
            $this->store(),
            new WikiTemplateRenderer($maxPlaceholders),
            new DoctrineOrmWikiSpaceRepository($this->em),
            $repository,
            new CallbackSpaceAccessChecker(fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => ($this->decide)($action, $space, $page)),
            $roles ?? new AllowAllWikiAccessChecker(),
            $pageService ?? $this->pageService(),
            new WikiSlugger(),
            $editorType,
            $this->providers,
            $resolver,
            new WikiQuotaGate($this->dispatcher),
            $mover ? new WikiPageMover($repository, $repository, null, $maxDepth, null, $runner) : null,
            $icons ? ($iconsOnCreate ? $iconService : null) : null,
            $events > 0 ? $this->dispatcher : null,
            $events > 1 ? new WikiEventDeferral() : null,
            clock: $clock,
            maxPerSpace: $maxPerSpace,
            maxBodyBytes: $maxBodyBytes,
            maxPlaceholders: $maxPlaceholders,
        );
    }
}
